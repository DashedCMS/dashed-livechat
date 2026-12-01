<?php

namespace Dashed\DashedLivechat\Ai\Tools;

use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedLivechat\Support\ChatFeatures;
use Dashed\DashedLivechat\Ai\Knowledge\ContentText;
use Dashed\DashedLivechat\Ai\Knowledge\EmbeddingService;
use Dashed\DashedLivechat\Ai\Knowledge\DatabaseSearchDriver;

use Dashed\DashedPages\Models\Page;
use Dashed\DashedArticles\Models\Article;
use Dashed\DashedLivechat\Ai\Contracts\ChatTool;
use Dashed\DashedLivechat\Models\ChatConversation;
use Dashed\DashedLivechat\Ai\Knowledge\Contracts\KnowledgeSearchDriver;

class SearchContentTool implements ChatTool
{
    public function __construct(private KnowledgeSearchDriver $driver)
    {
    }

    public function name(): string
    {
        return 'searchContent';
    }

    public function description(): string
    {
        return 'Zoek in pagina\'s en blogartikelen van deze website op trefwoord. Gebruik dit voor algemene info, beleid, en uitleg.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'Zoekterm.'],
                'types' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'enum' => ['pages', 'articles']],
                    'description' => 'Welke types doorzoeken; default beide.',
                ],
                'limit' => ['type' => 'integer'],
            ],
            'required' => ['query'],
        ];
    }

    public function handle(array $input, ChatConversation $conversation): array
    {
        $types = $input['types'] ?? ['pages', 'articles'];
        $limit = (int) ($input['limit'] ?? 5);
        $query = (string) ($input['query'] ?? '');
        $results = [];

        // Kennis v2: geef het passende stuk tekst mee, niet alleen titel en
        // link. Zonder tekst kon het model een vraag over beleid of verzending
        // niet beantwoorden en ging het gokken of doorverbinden.
        if (ChatFeatures::ragV2($conversation->site_id)) {
            return ['results' => $this->withExcerpts($types, $query, $limit, $conversation->site_id)];
        }

        if (in_array('pages', $types, true) && class_exists(\Dashed\DashedPages\Models\Page::class)) {
            foreach ($this->driver->search(Page::class, ['name', 'content'], $conversation->site_id, $query, $limit) as $p) {
                $results[] = ['type' => 'page', 'title' => $p->name, 'url' => rescue(fn () => $p->getUrl(), null, false)];
            }
        }

        if (in_array('articles', $types, true) && class_exists(\Dashed\DashedArticles\Models\Article::class)) {
            foreach ($this->driver->search(Article::class, ['name', 'content'], $conversation->site_id, $query, $limit) as $a) {
                $results[] = ['type' => 'article', 'title' => $a->name, 'url' => rescue(fn () => $a->getUrl(), null, false)];
            }
        }

        return ['results' => $results];
    }

    private function withExcerpts(array $types, string $query, int $limit, string $siteId): array
    {
        $limit = max(1, min($limit, 8));
        $length = (int) config('dashed-livechat.rag.excerpt_length', 700);
        $classes = array_filter([
            'page' => in_array('pages', $types, true) && class_exists(\Dashed\DashedPages\Models\Page::class) ? \Dashed\DashedPages\Models\Page::class : null,
            'article' => in_array('articles', $types, true) && class_exists(\Dashed\DashedArticles\Models\Article::class) ? \Dashed\DashedArticles\Models\Article::class : null,
        ]);

        $semantic = Customsetting::get('chat_search_driver', $siteId, 'fulltext') === 'embedding';
        $results = [];

        foreach ($classes as $type => $class) {
            $hits = $semantic
                ? rescue(fn () => app(EmbeddingService::class)->searchChunks($class, $siteId, $query, $limit), collect(), false)
                : collect();

            if ($hits->isEmpty()) {
                $hits = app(DatabaseSearchDriver::class)->search($class, ['name', 'content'], $siteId, $query, $limit)
                    ->map(fn ($model) => ['model' => $model, 'excerpt' => null]);
            }

            foreach ($hits as $hit) {
                $model = $hit['model'];
                $excerpt = $hit['excerpt'] ?: ContentText::snippet(ContentText::from($model->content), $query, $length);
                $results[] = [
                    'type' => $type,
                    'title' => ContentText::from($model->name),
                    'url' => rescue(fn () => $model->getUrl(), null, false),
                    'excerpt' => mb_substr((string) $excerpt, 0, $length + 10),
                ];
            }
        }

        return $results;
    }
}
