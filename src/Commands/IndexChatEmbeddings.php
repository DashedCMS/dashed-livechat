<?php

namespace Dashed\DashedLivechat\Commands;

use Illuminate\Console\Command;
use Dashed\DashedCore\Classes\Sites;
use Dashed\DashedLivechat\Models\ChatEmbedding;
use Dashed\DashedLivechat\Support\ChatFeatures;
use Dashed\DashedLivechat\Ai\Knowledge\KnowledgeSources;
use Dashed\DashedLivechat\Ai\Knowledge\ContentText;
use Dashed\DashedLivechat\Ai\Knowledge\ChatVisibility;
use Dashed\DashedCore\Models\BackgroundTask;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedLivechat\Ai\Knowledge\EmbeddingService;

class IndexChatEmbeddings extends Command
{
    protected $signature = 'chat:index-embeddings {site? : Site ID to index (defaults to all sites)}';

    protected $description = 'Index product and content embeddings for semantic search per site.';

    /**
     * De taak in het takenicoon van dashed-core. Pas aangemaakt bij de eerste
     * site die echt indexeert: op een site zonder embedding-zoekstrategie
     * doet deze dagelijkse ronde niets en hoort er ook geen taak te staan.
     */
    private ?BackgroundTask $task = null;

    private int $indexed = 0;

    public function handle(EmbeddingService $embeddings): int
    {
        try {
            $result = $this->indexSites($embeddings);
        } catch (\Throwable $e) {
            $this->task?->fail($e);

            throw $e;
        }

        $this->task?->progress($this->indexed);
        $this->task?->finish(__(':aantal items geïndexeerd.', ['aantal' => $this->indexed]));

        return $result;
    }

    private function indexSites(EmbeddingService $embeddings): int
    {
        $siteArg = $this->argument('site');

        $sites = $siteArg
            ? [['id' => $siteArg]]
            : Sites::getSites();

        foreach ($sites as $site) {
            $siteId = $site['id'];

            $driver = Customsetting::get('chat_search_driver', $siteId, 'fulltext');

            if ($driver !== 'embedding') {
                $this->line("Site {$siteId}: embedding-driver niet actief, overgeslagen.");

                continue;
            }

            $this->line("Site {$siteId}: embeddings indexeren...");

            // Achter class_exists, want een oudere dashed-core kent
            // BackgroundTask nog niet. Zonder starter en zonder melding: dit
            // draait elke nacht vanuit de planner.
            if (! $this->task && class_exists(BackgroundTask::class)) {
                $this->task = BackgroundTask::begin('chat-embeddings', __('Kennisindex van de chat bijwerken'), notify: false);
            }

            // Products (always available via dashed-ecommerce-core).
            $this->indexModel(
                \Dashed\DashedEcommerceCore\Models\Product::class,
                $siteId,
                $embeddings,
                fn ($p) => trim(ContentText::from($p->name) . ' ' . ContentText::from($p->short_description)),
            );

            // Pages (optional; dashed-pages).
            if (class_exists(\Dashed\DashedPages\Models\Page::class)) {
                $this->indexModel(
                    \Dashed\DashedPages\Models\Page::class,
                    $siteId,
                    $embeddings,
                    fn ($page) => trim(ContentText::from($page->name) . ' ' . ContentText::from($page->content)),
                );
            }

            // Articles (optional; dashed-articles).
            if (class_exists(\Dashed\DashedArticles\Models\Article::class)) {
                $this->indexModel(
                    \Dashed\DashedArticles\Models\Article::class,
                    $siteId,
                    $embeddings,
                    fn ($article) => trim(ContentText::from($article->name) . ' ' . ContentText::from($article->content)),
                );
            }

            // Geleerde antwoorden van medewerkers meenemen, zodat de bot bij
            // vergelijkbare vragen het echte collega-antwoord ophaalt.
            $learnings = ChatVisibility::apply(\Dashed\DashedLivechat\Models\ChatLearning::query(), $siteId);
            $this->pruneStale(\Dashed\DashedLivechat\Models\ChatLearning::class, $siteId, (clone $learnings)->select('id'));
            $learnings
                ->each(function ($l) use ($embeddings, $siteId) {
                    $text = trim(($l->question ?? '') . ' ' . ($l->answer ?? ''));
                    if ($text !== '') {
                        $embeddings->upsertFor($l, $text, $siteId);
                        $this->indexedOne();
                    }
                });

            $this->line("Site {$siteId}: klaar.");
        }

        return self::SUCCESS;
    }

    private function indexModel(string $modelClass, string $siteId, EmbeddingService $embeddings, callable $textFn): void
    {
        // Alleen wat de chat ook mag tonen: publiek, op deze site, binnen het
        // publicatievenster. Wat er niet meer aan voldoet gaat uit de index.
        $query = ChatVisibility::apply($modelClass::query(), $siteId);
        $this->pruneStale($modelClass, $siteId, (clone $query)->select((new $modelClass())->qualifyColumn((new $modelClass())->getKeyName())));

        $total = $query->count();

        if ($total === 0) {
            return;
        }

        $this->line("  {$modelClass}: {$total} record(s)...");

        // Kennis v2: in stukken, met de tekst erbij.
        if (ChatFeatures::ragV2($siteId) && ($source = KnowledgeSources::all()[$modelClass] ?? null)) {
            $query->each(function ($record) use ($embeddings, $source, $siteId) {
                [$title, $body] = $source($record);
                if (trim($title . $body) === '') {
                    return;
                }
                $embeddings->upsertChunksFor($record, $title, $body, $siteId);
                $this->indexedOne();
            });

            return;
        }

        $query->each(function ($record) use ($embeddings, $textFn, $siteId) {
            $text = $textFn($record);
            if ($text === '') {
                return;
            }
            $embeddings->upsertFor($record, $text, $siteId);
            $this->indexedOne();
        });
    }

    /**
     * Haal rijen weg voor records die niet meer zichtbaar zijn (verwijderd,
     * offline gehaald, van de site af). Anders blijven ze vindbaar tot iemand
     * de tabel met de hand leegt.
     */
    private function pruneStale(string $modelClass, string $siteId, \Illuminate\Database\Eloquent\Builder $visible): void
    {
        // Als subquery, niet als lijst id's: een grote catalogus loopt anders
        // tegen het maximum aantal placeholders van MySQL aan.
        ChatEmbedding::where('site_id', $siteId)
            ->where('embeddable_type', $modelClass)
            ->whereNotIn('embeddable_id', $visible->toBase())
            ->delete();
    }

    /**
     * Elke 25 items naar de taak, niet bij elk item: een shop heeft er
     * duizenden.
     */
    private function indexedOne(): void
    {
        $this->indexed++;

        if ($this->indexed % 25 === 0) {
            $this->task?->progress($this->indexed);
        }
    }
}
