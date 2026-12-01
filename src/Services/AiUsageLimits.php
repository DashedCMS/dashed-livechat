<?php

namespace Dashed\DashedLivechat\Services;

use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedLivechat\Enums\MessageRole;
use Dashed\DashedLivechat\Models\ChatMessage;
use Dashed\DashedLivechat\Models\ChatConversation;

/**
 * Plafonds op het aantal AI-antwoorden, per gesprek en per site per dag.
 * Een bot of een bezoeker die eindeloos doorvraagt kost anders onbegrensd
 * tokens. Wordt alleen toegepast met livechat_safety_v2_enabled aan.
 *
 * Telt AI-berichten in de eigen tabel in plaats van het AI-logboek: dat
 * legt in een wachtrij-job de actieve site vast, niet de site van het gesprek.
 */
class AiUsageLimits
{
    public function perConversation(string $siteId): int
    {
        return (int) Customsetting::get('chat_ai_max_replies_per_conversation', $siteId, config('dashed-livechat.limits.ai_replies_per_conversation', 40));
    }

    public function perSitePerDay(string $siteId): int
    {
        return (int) Customsetting::get('chat_ai_max_replies_per_site_per_day', $siteId, config('dashed-livechat.limits.ai_replies_per_site_per_day', 1000));
    }

    /** @return string|null de reden als een plafond bereikt is, anders null */
    public function exceeded(ChatConversation $conversation): ?string
    {
        if ($conversation->is_sandbox) {
            return null;
        }

        $max = $this->perConversation($conversation->site_id);
        if ($max > 0 && $conversation->messages()->where('role', MessageRole::Ai->value)->count() >= $max) {
            return 'conversation';
        }

        $maxSite = $this->perSitePerDay($conversation->site_id);
        if ($maxSite > 0) {
            $today = ChatMessage::query()
                ->where('role', MessageRole::Ai->value)
                ->where('created_at', '>=', now()->startOfDay())
                ->whereIn('chat_conversation_id', ChatConversation::query()->select('id')->where('site_id', $conversation->site_id))
                ->count();

            if ($today >= $maxSite) {
                return 'site';
            }
        }

        return null;
    }
}
