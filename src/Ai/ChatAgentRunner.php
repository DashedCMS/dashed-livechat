<?php

// src/Ai/ChatAgentRunner.php

namespace Dashed\DashedLivechat\Ai;

use Dashed\DashedLivechat\Models\ChatAgent;
use Dashed\DashedLivechat\Support\ChatFeatures;
use Dashed\DashedLivechat\Guardrails\OutputGuard;
use Dashed\DashedLivechat\Services\AiUsageLimits;
use Dashed\DashedLivechat\Guardrails\UntrustedContent;
use Dashed\DashedLivechat\Models\ChatMessage;
use Dashed\DashedLivechat\Models\ChatConversation;
use Dashed\DashedLivechat\Services\ConversationManager;

class ChatAgentRunner
{
    public function __construct(
        private ToolRegistry $registry,
        private SystemPromptBuilder $prompts,
        private ConversationManager $conversations,
    ) {
    }

    public function run(ChatConversation $conversation): ChatMessage
    {
        return $this->loop($conversation, null, null);
    }

    public function runStreaming(ChatConversation $conversation, callable $onText, ?callable $onReset = null): ChatMessage
    {
        return $this->loop($conversation, $onText, $onReset);
    }

    /**
     * Shared tool-loop used by both run() and runStreaming().
     *
     * @param callable|null $onText   Streaming text callback; null for polling path.
     * @param callable|null $onReset  Called before each turn after the first (streaming only); emits a reset signal to the browser.
     */
    protected function loop(ChatConversation $conversation, ?callable $onText, ?callable $onReset): ChatMessage
    {
        /** @var ChatAgent $agent */
        $agent = $conversation->aiAgent;
        $tools = $this->registry->forAgent($agent);
        $toolSchema = $this->registry->anthropicSchema($tools, $conversation);

        $summary = app(\Dashed\DashedLivechat\Services\ConversationSummarizer::class)->summaryFor($conversation);
        $messages = $this->buildHistory($conversation, $summary !== null);
        $system = $this->prompts->build($agent, $conversation);
        if ($summary) {
            $system .= "\n\nSamenvatting van het eerdere gesprek (context):\n" . $summary;
        }

        // Veiligheid v2 (per site, standaard uit): plafonds, tool-resultaten
        // als gemarkeerde data, en geen e-mailadres of telefoonnummer in het
        // antwoord dat het model niet in dit gesprek zag. Het antwoord wordt
        // dan niet live gestreamd, want wat al in de browser staat valt niet
        // meer op te schonen; de bezoeker krijgt het in één keer.
        $safety = ChatFeatures::safetyV2($conversation->site_id);
        if ($safety && ($limit = app(AiUsageLimits::class)->exceeded($conversation)) !== null) {
            return $this->limitReached($conversation, $agent, $limit, $onText);
        }
        $streamText = $safety ? null : $onText;
        $seen = $safety ? array_merge([$system], array_column($messages, 'content')) : [];

        $maxIterations = (int) config('dashed-livechat.max_tool_iterations', 5);
        $toolTrace = [];
        $tokensIn = 0;
        $tokensOut = 0;

        for ($i = 0; $i < $maxIterations; $i++) {
            // I1: before each turn after the first, reset the browser's live buffer
            // so pre-tool "thinking" text is not concatenated with the final answer.
            if ($i > 0 && $onReset !== null && $streamText !== null) {
                ($onReset)();
            }

            if ($streamText !== null) {
                $response = LivechatAi::requireClaude()->streamMessages($messages, [
                    'system' => $system,
                    'tools' => $toolSchema,
                    'model' => $agent->model,
                    'temperature' => $agent->temperature,
                    'max_tokens' => (int) ($agent->max_tokens ?: 1536),
                    'cache' => true,
                    'purpose' => 'livechat',
                ], $streamText);
            } else {
                $response = LivechatAi::requireClaude()->messages($messages, [
                    'system' => $system,
                    'tools' => $toolSchema,
                    'model' => $agent->model,
                    'temperature' => $agent->temperature,
                    'max_tokens' => (int) ($agent->max_tokens ?: 1536),
                    'cache' => true,
                    'purpose' => 'livechat',
                ]);
            }

            if ($response === null) {
                return $this->conversations->addAiMessage(
                    $conversation,
                    $agent,
                    'Sorry, ik kon je vraag niet volledig afronden. Wil je het anders formuleren?',
                    $toolTrace,
                    $tokensIn,
                    $tokensOut
                );
            }

            $tokensIn += $response['usage']['input_tokens'] ?? 0;
            $tokensOut += $response['usage']['output_tokens'] ?? 0;

            $content = $response['content'] ?? [];

            // Voeg de assistant-turn toe aan de messages (volledige content-blokken).
            $messages[] = ['role' => 'assistant', 'content' => $content];

            if (($response['stop_reason'] ?? null) !== 'tool_use') {
                $text = $this->extractText($content);

                if ($safety) {
                    [$text, $redacted] = OutputGuard::redact($text, $seen);
                    if ($redacted > 0) {
                        $conversation->events()->create(['type' => 'output_redacted', 'payload' => ['count' => $redacted]]);
                    }
                    if ($onText !== null && $text !== '') {
                        ($onText)($text);
                    }
                }

                return $this->conversations->addAiMessage($conversation, $agent, $text, $toolTrace, $tokensIn, $tokensOut);
            }

            // Voer elke tool_use uit en bouw één user-turn met tool_results.
            $toolResults = [];
            foreach ($content as $block) {
                if (($block['type'] ?? null) !== 'tool_use') {
                    continue;
                }
                $tool = $this->registry->get($block['name']);
                $result = $tool
                    ? $tool->handle($block['input'] ?? [], $conversation)
                    : ['error' => 'unknown_tool'];

                $trace = ['name' => $block['name'], 'input' => $this->maskInput($block['input'] ?? [])];
                // Productresultaten meenemen zodat de widget productkaarten kan tonen.
                if (in_array($block['name'], ['searchProducts', 'getProduct'], true) && ! empty($result['results']) && is_array($result['results'])) {
                    $trace['products'] = collect($result['results'])
                        ->take(6)
                        ->map(fn ($p) => [
                            'name' => $p['name'] ?? '',
                            'price' => $p['price'] ?? null,
                            'image' => $p['image'] ?? null,
                            'url' => $p['url'] ?? null,
                        ])
                        ->values()
                        ->all();
                }
                $toolTrace[] = $trace;
                $encoded = $safety ? UntrustedContent::wrap($result) : json_encode($result);
                if ($safety) {
                    $seen[] = $encoded;
                }
                $toolResults[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $block['id'],
                    'content' => $encoded,
                ];
            }
            $messages[] = ['role' => 'user', 'content' => $toolResults];
        }

        // Loop-limiet bereikt: geef een nette fallback.
        return $this->conversations->addAiMessage(
            $conversation,
            $agent,
            'Sorry, ik kon je vraag niet volledig afronden. Wil je het anders formuleren?',
            $toolTrace,
            $tokensIn,
            $tokensOut
        );
    }

    protected function limitReached(ChatConversation $conversation, ChatAgent $agent, string $limit, ?callable $onText): ChatMessage
    {
        $conversation->events()->create(['type' => 'ai_limit_reached', 'payload' => ['limit' => $limit]]);

        $text = __('Ik haal er een collega bij die je verder helpt.');
        $message = $this->conversations->addAiMessage($conversation, $agent, $text);
        if ($onText !== null) {
            ($onText)($text);
        }

        // Bij het dagplafond van de site niet elk nieuw gesprek medewerkers laten
        // mailen en pushen: een keer per site per dag.
        $notify = $limit !== 'site'
            || \Illuminate\Support\Facades\Cache::add('chat-ai-site-limit:'.$conversation->site_id.':'.now()->toDateString(), true, now()->endOfDay());
        if ($notify) {
            app(\Dashed\DashedLivechat\Services\HandoffService::class)->escalateForFailure($conversation, 'AI-plafond bereikt ('.$limit.')');
        }

        return $message;
    }

    /** @return array<int, array{role:string, content:mixed}> */
    protected function buildHistory(ChatConversation $conversation, bool $hasSummary = false): array
    {
        $limit = $hasSummary
            ? (int) config('dashed-livechat.summary_keep_recent', 10)
            : (int) config('dashed-livechat.history_limit', 20);

        // reorder() overschrijft de default orderBy('id') ASC van de
        // messages()-relatie; anders blijft de query ASC en draait reverse()
        // de geschiedenis juist verkeerd om (Claude kreeg het gesprek dan
        // achterstevoren en reageerde op het eerste bericht).
        $history = $conversation->messages()
            ->whereIn('role', ['visitor', 'ai'])
            ->where('is_internal', false)
            ->reorder('id', 'desc')->limit($limit)->get()->reverse()
            ->map(fn (ChatMessage $m) => [
                'role' => $m->role === 'visitor' ? 'user' : 'assistant',
                'content' => $m->content,
            ])->values()->all();

        return $this->normalizeForClaude($history);
    }

    /**
     * Anthropic eist dat de reeks met een user-bericht begint en dat rollen
     * alterneren. Door het schuivende history-venster (of een AI-begroeting
     * vooraan) kan de reeks met een assistant-bericht beginnen of twee
     * same-role berichten achter elkaar bevatten; beide leveren een 400 op.
     * Hier laten we leidende non-user berichten vallen en voegen we
     * opeenvolgende same-role berichten samen.
     *
     * @param  array<int, array{role:string, content:string}>  $messages
     * @return array<int, array{role:string, content:string}>
     */
    protected function normalizeForClaude(array $messages): array
    {
        while (! empty($messages) && ($messages[0]['role'] ?? null) !== 'user') {
            array_shift($messages);
        }

        $normalized = [];
        foreach ($messages as $message) {
            $content = trim((string) ($message['content'] ?? ''));
            if ($content === '') {
                continue;
            }

            $lastIndex = count($normalized) - 1;
            if ($lastIndex >= 0 && $normalized[$lastIndex]['role'] === $message['role']) {
                $normalized[$lastIndex]['content'] .= "\n\n" . $content;

                continue;
            }

            $normalized[] = ['role' => $message['role'], 'content' => $content];
        }

        return $normalized;
    }

    protected function extractText(array $content): string
    {
        return collect($content)
            ->where('type', 'text')
            ->pluck('text')
            ->implode("\n");
    }

    protected function maskInput(array $input): array
    {
        foreach (['orderNumber', 'email', 'postcode'] as $sensitive) {
            if (array_key_exists($sensitive, $input)) {
                $input[$sensitive] = \Dashed\DashedLivechat\Services\OrderVerification::mask((string) $input[$sensitive]);
            }
        }

        return $input;
    }
}
