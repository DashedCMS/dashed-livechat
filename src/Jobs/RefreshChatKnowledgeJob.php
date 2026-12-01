<?php

namespace Dashed\DashedLivechat\Jobs;

use Illuminate\Bus\Queueable;
use Dashed\DashedCore\Classes\Sites;
use Illuminate\Queue\InteractsWithQueue;
use Dashed\DashedCore\Models\Customsetting;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Dashed\DashedLivechat\Models\ChatEmbedding;
use Dashed\DashedLivechat\Support\ChatFeatures;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Dashed\DashedLivechat\Ai\Knowledge\ChatVisibility;
use Dashed\DashedLivechat\Ai\Knowledge\EmbeddingService;
use Dashed\DashedLivechat\Ai\Knowledge\KnowledgeSources;

/**
 * Kennis v2: werk de index van een record bij kort na het opslaan, op elke
 * site waar kennis v2 en de semantische zoekstrategie aan staan. Voorheen
 * gebeurde dat alleen 's nachts, dus een gewijzigde retourtermijn of een
 * offline gehaald product bleef tot de volgende ochtend in de chat staan.
 */
class RefreshChatKnowledgeJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    /** Een verloren job mag het slot niet eeuwig vasthouden. */
    public int $uniqueFor = 3600;

    public function __construct(public string $modelClass, public int|string $modelId)
    {
    }

    public function uniqueId(): string
    {
        return $this->modelClass . ':' . $this->modelId;
    }

    /** De sites waarvoor bijwerken zin heeft. */
    public static function sites(): array
    {
        return collect(rescue(fn () => Sites::getSites(), [], false))
            ->pluck('id')
            ->filter(fn ($siteId) => ChatFeatures::ragV2((string) $siteId)
                && Customsetting::get('chat_search_driver', (string) $siteId, 'fulltext') === 'embedding')
            ->map(fn ($siteId) => (string) $siteId)
            ->values()
            ->all();
    }

    public function handle(EmbeddingService $embeddings): void
    {
        if (! isset(KnowledgeSources::all()[$this->modelClass])) {
            return;
        }

        foreach (self::sites() as $siteId) {
            $model = ChatVisibility::apply($this->modelClass::query(), $siteId)
                ->whereKey($this->modelId)
                ->first();

            if (! $model) {
                ChatEmbedding::where('site_id', $siteId)
                    ->where('embeddable_type', $this->modelClass)
                    ->where('embeddable_id', $this->modelId)
                    ->delete();

                continue;
            }

            [$title, $body] = KnowledgeSources::textFor($model);
            if (trim($title . $body) !== '') {
                $embeddings->upsertChunksFor($model, $title, $body, $siteId);
            }
        }
    }
}
