<?php

namespace Dashed\DashedLivechat\Ai\Knowledge;

use Dashed\DashedAi\Facades\Ai;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Model;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedLivechat\Models\ChatEmbedding;

class EmbeddingService
{
    public function vectorFor(string $text): array
    {
        return Ai::embed($text, ['purpose' => 'livechat-embedding']) ?: [];
    }

    public function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        $n = min(count($a), count($b));

        for ($i = 0; $i < $n; $i++) {
            $dot += $a[$i] * $b[$i];
            $na += $a[$i] ** 2;
            $nb += $b[$i] ** 2;
        }

        if ($na == 0.0 || $nb == 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($na) * sqrt($nb));
    }

    public function hasIndex(string $modelClass, string $siteId): bool
    {
        return ChatEmbedding::where('site_id', $siteId)
            ->where('embeddable_type', $modelClass)
            ->exists();
    }

    public function upsertFor(Model $model, string $text, string $siteId): void
    {
        $hash = sha1($text);

        $chunked = $this->supportsChunks();
        $rows = ChatEmbedding::where('site_id', $siteId)
            ->where('embeddable_type', $model::class)
            ->where('embeddable_id', $model->getKey());

        $existing = (clone $rows)->when($chunked, fn ($q) => $q->where('chunk_index', 0))->first();
        $extraChunks = $chunked && (clone $rows)->where('chunk_index', '>', 0)->exists();

        if ($existing && $existing->content_hash === $hash && ! $extraChunks) {
            return;
        }

        // Van stukken (kennis v2) terug naar een rij per record.
        if ($extraChunks) {
            (clone $rows)->where('chunk_index', '>', 0)->delete();
        }

        ChatEmbedding::updateOrCreate(
            ['site_id' => $siteId, 'embeddable_type' => $model::class, 'embeddable_id' => $model->getKey()] + ($chunked ? ['chunk_index' => 0] : []),
            ['content_hash' => $hash, 'vector' => $this->vectorFor($text)] + ($chunked ? ['content' => null] : []),
        );
    }

    /**
     * Kennis v2: het record in stukken, elk met een eigen vector en de tekst
     * erbij, zodat zoeken het passende stuk kan teruggeven in plaats van
     * alleen de titel. De titel gaat voor elk stuk mee in de vector.
     */
    public function upsertChunksFor(Model $model, string $title, string $body, string $siteId): void
    {
        if (! $this->supportsChunks() || ! KnowledgeSources::chunked($model::class)) {
            $this->upsertFor($model, trim($title . ' ' . $body), $siteId);

            return;
        }

        $size = (int) config('dashed-livechat.rag.chunk_size', 900);
        $overlap = (int) config('dashed-livechat.rag.chunk_overlap', 150);
        $max = max(1, (int) config('dashed-livechat.rag.max_chunks_per_record', 12));
        $hash = sha1('v2|' . $size . '|' . $overlap . '|' . $max . '|' . $title . '|' . $body);

        $rows = ChatEmbedding::where('site_id', $siteId)
            ->where('embeddable_type', $model::class)
            ->where('embeddable_id', $model->getKey());

        if ((clone $rows)->where('chunk_index', 0)->value('content_hash') === $hash) {
            return;
        }

        $chunks = array_slice(TextChunker::chunk($body, $size, $overlap), 0, $max) ?: [''];
        $new = [];
        foreach ($chunks as $index => $chunk) {
            $vector = $this->vectorFor(trim($title . "\n" . $chunk));
            if (! $vector) {
                // Geen vector (provider weg of fout): de oude index laten staan.
                return;
            }
            $new[] = [
                'site_id' => $siteId,
                'embeddable_type' => $model::class,
                'embeddable_id' => $model->getKey(),
                'chunk_index' => $index,
                'content_hash' => $hash,
                'content' => $chunk === '' ? null : $chunk,
                'vector' => json_encode($vector),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        // Na opslaan en de nachtronde kunnen tegelijk hetzelfde record doen.
        \Illuminate\Support\Facades\Cache::lock('chat-embedding:' . $siteId . ':' . $model::class . ':' . $model->getKey(), 30)
            ->block(10, fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($rows, $new) {
                (clone $rows)->delete();
                ChatEmbedding::insert($new);
            }));
    }

    /**
     * Kennis v2: per record het best passende stuk, gesorteerd op score.
     *
     * @return Collection<int, array{model: Model, excerpt: ?string, score: float}>
     */
    public function searchChunks(string $modelClass, string $siteId, string $term, int $limit): Collection
    {
        if (trim($term) === '' || ! $this->hasIndex($modelClass, $siteId)) {
            return collect();
        }

        $queryVec = $this->vectorFor($term);
        if (! $queryVec) {
            return collect();
        }

        $threshold = (float) Customsetting::get('chat_embedding_threshold', $siteId, 0.75);
        $columns = ['embeddable_id', 'vector'];
        if ($this->supportsChunks()) {
            $columns[] = 'content';
        }

        $best = ChatEmbedding::where('site_id', $siteId)
            ->where('embeddable_type', $modelClass)
            ->get($columns)
            ->map(fn ($row) => [
                'id' => $row->embeddable_id,
                'excerpt' => $row->content ?? null,
                'score' => $this->cosine($queryVec, $row->vector ?? []),
            ])
            ->filter(fn ($row) => $row['score'] >= $threshold)
            ->sortByDesc('score')
            ->unique('id')
            ->take($limit)
            ->values();

        if ($best->isEmpty()) {
            return collect();
        }

        $query = $modelClass::query()->whereIn((new $modelClass())->getKeyName(), $best->pluck('id'));
        $models = ChatVisibility::apply($query, $siteId)->get()->keyBy->getKey();

        return $best
            ->filter(fn ($row) => $models->has($row['id']))
            ->map(fn ($row) => ['model' => $models->get($row['id']), 'excerpt' => $row['excerpt'], 'score' => $row['score']])
            ->values();
    }

    private static ?bool $chunkColumn = null;

    public function supportsChunks(): bool
    {
        return self::$chunkColumn ??= rescue(fn () => \Illuminate\Support\Facades\Schema::hasColumn('dashed__chat_embeddings', 'chunk_index'), false, false);
    }

    public function searchModels(string $modelClass, string $siteId, string $term, int $limit): Collection
    {
        // Zonder index geen betaalde embedding-aanroep: de zoekopdracht zou
        // toch leeg terugkomen en dan op de volledige-tekstzoeker terugvallen.
        if (trim($term) === '' || ! $this->hasIndex($modelClass, $siteId)) {
            return collect();
        }

        $queryVec = $this->vectorFor($term);

        if (! $queryVec) {
            return collect();
        }

        $rows = ChatEmbedding::where('site_id', $siteId)
            ->where('embeddable_type', $modelClass)
            ->get();

        $threshold = (float) Customsetting::get('chat_embedding_threshold', $siteId, 0.75);

        $ranked = $rows
            ->map(fn ($row) => [
                'id' => $row->embeddable_id,
                'score' => $this->cosine($queryVec, $row->vector ?? []),
            ])
            ->filter(fn ($row) => $row['score'] >= $threshold)
            ->sortByDesc('score')
            ->unique('id')
            ->take($limit)
            ->pluck('id');

        if ($ranked->isEmpty()) {
            return collect();
        }

        // Opnieuw door de zichtbaarheid: de index wordt 's nachts bijgewerkt,
        // dus een product dat intussen offline ging of van de site af is
        // gehaald, staat er nog in.
        $query = $modelClass::query()->whereIn((new $modelClass())->getKeyName(), $ranked);
        $models = ChatVisibility::apply($query, $siteId)->get()->keyBy->getKey();

        return $ranked->map(fn ($id) => $models->get($id))->filter()->values();
    }
}
