<?php

namespace Dashed\DashedLivechat\Ai\Tools;

use Dashed\DashedPages\Models\Page;
use Dashed\DashedLivechat\Ai\Contracts\ChatTool;
use Dashed\DashedLivechat\Models\ChatConversation;

class GetPageTool implements ChatTool
{
    public function name(): string
    {
        return 'getPage';
    }

    public function description(): string
    {
        return 'Haal de inhoud van een specifieke pagina op via de slug.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'slug' => ['type' => 'string'],
            ],
            'required' => ['slug'],
        ];
    }

    public function handle(array $input, ChatConversation $conversation): array
    {
        if (! class_exists(\Dashed\DashedPages\Models\Page::class)) {
            return ['found' => false];
        }

        $locale = $conversation->locale ?: app()->getLocale();

        $page = \Dashed\DashedLivechat\Ai\Knowledge\ChatVisibility::apply(Page::query(), $conversation->site_id)
            ->where('slug->' . $locale, $input['slug'] ?? null)
            ->first();

        if (! $page) {
            return ['found' => false];
        }

        $result = [
            'found' => true,
            'title' => $page->name,
            'url' => rescue(fn () => $page->getUrl(), null, false),
        ];

        // Kennis v2: de tekst van de pagina zelf, begrensd.
        if (\Dashed\DashedLivechat\Support\ChatFeatures::ragV2($conversation->site_id)) {
            $result['content'] = \Dashed\DashedLivechat\Ai\Knowledge\ContentText::from($page->content, 3 * (int) config('dashed-livechat.rag.excerpt_length', 700));
        }

        return $result;
    }
}
