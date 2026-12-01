<?php

namespace Dashed\DashedLivechat\Ai\Knowledge;

use Illuminate\Database\Eloquent\Model;

/**
 * Welke modellen in de kennisindex van de chat staan, en welke tekst ervan.
 * Een plek voor de nachtelijke index en het bijwerken na opslaan.
 */
class KnowledgeSources
{
    /** @return array<class-string<Model>, callable(Model): array{0: string, 1: string}> */
    public static function all(): array
    {
        $sources = [];

        if (class_exists(\Dashed\DashedEcommerceCore\Models\Product::class)) {
            $sources[\Dashed\DashedEcommerceCore\Models\Product::class] = fn (Model $p) => [
                ContentText::from($p->name),
                ContentText::from($p->short_description),
            ];
        }

        if (class_exists(\Dashed\DashedPages\Models\Page::class)) {
            $sources[\Dashed\DashedPages\Models\Page::class] = fn (Model $page) => [ContentText::from($page->name), ContentText::from($page->content)];
        }

        if (class_exists(\Dashed\DashedArticles\Models\Article::class)) {
            $sources[\Dashed\DashedArticles\Models\Article::class] = fn (Model $article) => [
                ContentText::from($article->name),
                trim(ContentText::from($article->excerpt ?? null) . ' ' . ContentText::from($article->content)),
            ];
        }

        return $sources;
    }

    /**
     * Producten krijgen geen stukken: naam en korte omschrijving in een
     * vector, zoals voorheen. In stukken zou een catalogus tot twaalf keer
     * zoveel betaalde embeddings en vectoren per zoekopdracht kosten.
     */
    public static function chunked(string $modelClass): bool
    {
        return $modelClass !== \Dashed\DashedEcommerceCore\Models\Product::class;
    }

    /** @return array{0: string, 1: string}|null */
    public static function textFor(Model $model): ?array
    {
        $fn = self::all()[$model::class] ?? null;

        return $fn ? $fn($model) : null;
    }
}
