<?php

namespace Dashed\DashedLivechat\Ai\Knowledge;

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Builder;

/**
 * Wat de chat over een site mag vinden: alleen publieke inhoud van precies
 * die site, binnen een eventuele start- en einddatum.
 *
 * Bewust niet publicShowable(): die scope filtert op de actieve site
 * (Sites::getActive()), en in een wachtrij-job is dat de standaardsite en niet
 * de site van het gesprek. Daarnaast laat hij voor een ingelogde beheerder
 * alles door, ook concepten, en het streaming-antwoord draait in het verzoek
 * van de bezoeker, die zo'n beheerder kan zijn.
 */
class ChatVisibility
{
    /** @var array<string, array<string, true>> */
    private static array $columns = [];

    public static function apply(Builder $query, string $siteId): Builder
    {
        $model = $query->getModel();
        $columns = self::columns($model);

        // Dicht bij twijfel: zonder kolomlijst of zonder sitekolom weten we
        // niet wat van deze site is, dus geven we niets terug.
        if ($columns === null || (! isset($columns['site_ids']) && ! isset($columns['site_id']))) {
            return $query->whereRaw('1 = 0');
        }

        if (isset($columns['site_ids'])) {
            $query->whereJsonContains($model->qualifyColumn('site_ids'), $siteId);
        } else {
            $query->where($model->qualifyColumn('site_id'), $siteId);
        }

        if (self::has($model, 'public')) {
            $query->where($model->qualifyColumn('public'), 1);
        }

        if (self::has($model, 'is_active')) {
            $query->where($model->qualifyColumn('is_active'), true);
        }

        $now = now()->format('Y-m-d H:i:s');
        if (self::has($model, 'start_date')) {
            $query->where(fn ($q) => $q->whereNull($model->qualifyColumn('start_date'))->orWhere($model->qualifyColumn('start_date'), '<=', $now));
        }
        if (self::has($model, 'end_date')) {
            $query->where(fn ($q) => $q->whereNull($model->qualifyColumn('end_date'))->orWhere($model->qualifyColumn('end_date'), '>=', $now));
        }

        return $query;
    }

    private static function has($model, string $column): bool
    {
        return isset(self::columns($model)[$column]);
    }

    /** @return array<string, true>|null null als de kolommen niet te lezen zijn (niet onthouden) */
    private static function columns($model): ?array
    {
        $table = $model->getTable();
        if (isset(self::$columns[$table])) {
            return self::$columns[$table];
        }

        $list = rescue(fn () => Schema::getColumnListing($table), null, false);
        if (! is_array($list) || $list === []) {
            return null;
        }

        return self::$columns[$table] = array_fill_keys($list, true);
    }

    /** Voor tests: een migratie tussen twee tests kan kolommen toevoegen. */
    public static function flush(): void
    {
        self::$columns = [];
    }
}
