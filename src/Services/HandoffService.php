<?php

// src/Services/HandoffService.php

namespace Dashed\DashedLivechat\Services;

use Dashed\DashedCore\Models\User;
use Illuminate\Support\Facades\Mail;
use Dashed\DashedLivechat\Enums\AgentType;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedLivechat\Models\ChatAgent;
use Dashed\DashedLivechat\Enums\ConversationMode;
use Dashed\DashedLivechat\Models\ChatConversation;
use Dashed\DashedLivechat\Mail\HandoffNotificationMail;

class HandoffService
{
    public function __construct(private OpeningHoursService $hours)
    {
    }

    public function requestHandoff(ChatConversation $c, ?string $reason = null): array
    {
        // Buiten openingstijden schuiven we alleen door als er minstens één
        // actieve agent is die ook buiten werktijden berichten mag ontvangen.
        // Zo niet, dan blijft het oude "gesloten"-gedrag gelden.
        if (! $this->hours->isOpen($c->site_id) && ! $this->hasOutsideHoursAgents($c->site_id)) {
            $behavior = \Dashed\DashedCore\Models\Customsetting::get('chat_out_of_hours_behavior', $c->site_id, 'ai_only');
            $next = $this->hours->nextOpening($c->site_id);

            return [
                'status' => 'closed',
                'behavior' => $behavior,
                'next_opening' => $next?->format('Y-m-d H:i'),
                'message' => 'We zijn nu niet bemand. Ik help je zelf graag verder'
                    . ($next ? '; een collega is er weer vanaf ' . $next->format('d-m H:i') . '.' : '.'),
            ];
        }

        $this->performHandoff($c, $reason);

        return ['status' => 'requested', 'message' => 'Ik haal er een collega bij, een moment geduld.'];
    }

    /**
     * Schuift een gesprek altijd door naar een medewerker (zonder
     * openingstijden-check). Bedoeld voor het geval de AI niet kan antwoorden:
     * de bot kan het zelf niet afhandelen, dus er moet hoe dan ook een mens bij.
     */
    public function escalateForFailure(ChatConversation $c, ?string $reason = 'AI niet beschikbaar'): void
    {
        $this->performHandoff($c, $reason);
    }

    /**
     * Start een mensen-bemand gesprek (er is geen AI-agent): zet op
     * wacht-op-medewerker en notificeer de medewerkers die nu "aan staan".
     * Binnen openingstijden alle actieve agents, daarbuiten enkel agents met
     * `receive_outside_hours` (zie notifyAgents).
     */
    public function startHumanChat(ChatConversation $c): void
    {
        $this->performHandoff($c, 'Mensen-bemande chat', fromAi: false);
    }

    /**
     * Voert de daadwerkelijke doorschuif uit: mode op wacht-op-medewerker,
     * event loggen, medewerkers + app notificeren.
     */
    private function performHandoff(ChatConversation $c, ?string $reason, bool $fromAi = true): void
    {
        // De lokale statusverandering geldt ook voor sandbox-gesprekken (zo
        // ziet de agent-testomgeving dat er een escalatie plaatsvond), maar
        // sandbox-gesprekken mogen nooit echte medewerkers/apparaten
        // notificeren — dat gebeurt hieronder pas ná deze guard.
        // Vanuit de AI (tool of fout): staat het gesprek al in de wachtrij of
        // bij een medewerker, dan niet opnieuw iedereen mailen en pushen, en
        // een medewerker die het al overnam niet terugzetten naar de wachtrij.
        // De AI kan de handoff-tool in één beurt meer dan eens aanroepen.
        // Verse stand uit de database: een medewerker kan het gesprek tijdens
        // de AI-beurt hebben overgenomen.
        if ($fromAi && $c->exists) {
            $c->mode = $c->newQueryWithoutScopes()->whereKey($c->getKey())->value('mode') ?? $c->mode;
        }

        if ($fromAi && in_array($c->mode, [ConversationMode::WaitingHuman->value, ConversationMode::Human->value], true)) {
            $c->events()->create(['type' => 'handoff_repeated', 'payload' => ['reason' => $reason]]);

            return;
        }

        $c->forceFill(['mode' => ConversationMode::WaitingHuman->value])->save();
        $c->events()->create(['type' => 'handoff_requested', 'payload' => ['reason' => $reason]]);

        if ($c->is_sandbox) {
            return;
        }

        $this->notifyAgents($c, $reason);

        app(\Dashed\DashedLivechat\Services\WebPushService::class)->notify(
            $c,
            'handoff',
            'Nieuwe chat',
            ($c->visitor_name ?: 'Een bezoeker') . ' wacht op een medewerker',
        );

        // Push-notificatie naar de app (alleen als de mobile-api geïnstalleerd is),
        // naar precies wie ChatAccess voor deze site toelaat.
        rescue(fn () => \Dashed\DashedLivechat\Support\ChatPush::send(
            siteId: (string) $c->site_id,
            type: 'chat.handoff',
            title: __('Nieuwe chat'),
            body: __(':naam wacht op een medewerker', ['naam' => $c->visitor_name ?: __('Een bezoeker')]),
            route: "/conversation/{$c->id}",
            data: ['type' => 'conversation', 'id' => $c->id],
            category: 'chat_handoff',
        ));
    }

    public function takeOver(ChatConversation $c, ChatAgent $humanAgent): void
    {
        $c->forceFill(['mode' => ConversationMode::Human->value, 'assigned_agent_id' => $humanAgent->id])->save();
        $c->events()->create(['type' => 'handoff_taken', 'agent_id' => $humanAgent->id]);
    }

    public function release(ChatConversation $c): void
    {
        $c->events()->create(['type' => 'handoff_released', 'agent_id' => $c->assigned_agent_id]);
        $c->forceFill(['mode' => ConversationMode::Ai->value, 'assigned_agent_id' => null])->save();
    }

    public function humanAgentForUser(User $user, string $siteId): ChatAgent
    {
        return ChatAgent::firstOrCreate(
            ['site_id' => $siteId, 'type' => AgentType::Human->value, 'user_id' => $user->id],
            [
                'name' => $user->name ?? trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: 'Medewerker',
                'email' => $user->email,
                'is_active' => true,
            ],
        );
    }

    protected function notifyAgents(ChatConversation $c, ?string $reason): void
    {
        if (! Customsetting::get('chat_handoff_notifications', $c->site_id, true)) {
            return;
        }

        $query = ChatAgent::where('site_id', $c->site_id)
            ->where('type', AgentType::Human->value)
            ->where('is_active', true)
            ->whereNotNull('email');

        // Buiten openingstijden notificeren we enkel agents die dat expliciet
        // mogen ontvangen.
        if (! $this->hours->isOpen($c->site_id)) {
            $query->where('receive_outside_hours', true);
        }

        $emails = $query->pluck('email')->filter()->unique()->all();

        foreach ($emails as $email) {
            // Eén kapot adres of een haperende mailserver mag de handoff zelf
            // (en het antwoord aan de bezoeker) niet laten mislukken.
            rescue(fn () => Mail::to($email)->send(new HandoffNotificationMail($c, $reason)));
        }
    }

    /**
     * Is er minstens één actieve (human) agent die buiten openingstijden
     * berichten/handoffs mag ontvangen?
     */
    protected function hasOutsideHoursAgents(string $siteId): bool
    {
        return ChatAgent::where('site_id', $siteId)
            ->where('type', AgentType::Human->value)
            ->where('is_active', true)
            ->where('receive_outside_hours', true)
            ->exists();
    }
}
