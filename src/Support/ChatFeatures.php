<?php

namespace Dashed\DashedLivechat\Support;

use Dashed\DashedCore\Models\Customsetting;

/**
 * Schakelaars per site voor nieuw chatbotgedrag. Alle drie standaard uit,
 * zodat een update niets verandert tot een beheerder ze aanzet.
 */
class ChatFeatures
{
    public const RAG_V2 = 'livechat_rag_v2_enabled';

    public const ORDER_LOOKUP_V2 = 'livechat_order_lookup_v2_enabled';

    public const SAFETY_V2 = 'livechat_safety_v2_enabled';

    public static function ragV2(?string $siteId): bool
    {
        return self::on(self::RAG_V2, $siteId);
    }

    public static function orderLookupV2(?string $siteId): bool
    {
        return self::on(self::ORDER_LOOKUP_V2, $siteId);
    }

    public static function safetyV2(?string $siteId): bool
    {
        return self::on(self::SAFETY_V2, $siteId);
    }

    private static function on(string $key, ?string $siteId): bool
    {
        if ($siteId === null || $siteId === '') {
            return false;
        }

        return (bool) rescue(fn () => Customsetting::get($key, $siteId, false), false, false);
    }
}
