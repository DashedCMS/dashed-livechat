<?php

namespace Dashed\DashedLivechat\Services;

use Illuminate\Support\Facades\RateLimiter;
use Dashed\DashedLivechat\Models\ChatEvent;
use Dashed\DashedLivechat\Support\ChatFeatures;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedLivechat\Models\ChatConversation;

class OrderVerification
{
    public function verify(ChatConversation $conversation, ?string $orderNumber, ?string $email, ?string $postcode = null): OrderVerificationResult
    {
        $max = (int) config('dashed-livechat.order_lookup_max_attempts', 5);
        $v2 = ChatFeatures::orderLookupV2($conversation->site_id);

        if ($conversation->order_lookup_attempts >= $max || ($v2 && $this->ipBlocked($conversation))) {
            $this->logEvent($conversation, 'order_verify_blocked', $orderNumber, $email);

            return new OrderVerificationResult('blocked');
        }

        $orderNumber = trim((string) $orderNumber);
        $email = trim((string) $email);
        $postcode = $v2 ? self::normalizePostcode($postcode) : '';

        // Lege invoer telt niet als poging; vraag gewoon opnieuw.
        if ($orderNumber === '' || ($email === '' && $postcode === '')) {
            return new OrderVerificationResult('not_found');
        }

        // Elke volwaardige poging telt mee (anti brute-force), ook een succesvolle.
        $conversation->increment('order_lookup_attempts');
        if ($v2) {
            // Ook over gesprekken heen: een nieuw gesprek begint anders weer bij nul.
            RateLimiter::hit($this->ipKey($conversation), 3600);
        }

        if (! class_exists(Order::class)) {
            return new OrderVerificationResult('not_found');
        }

        $order = Order::query()
            ->where('site_id', $conversation->site_id)
            ->when(
                $email !== '',
                fn ($q) => $q->whereRaw('LOWER(email) = ?', [mb_strtolower($email)]),
                // Alleen de postcode van het afleveradres: die staat op het
                // pakket. Vergeleken zonder spaties en hoofdletterongevoelig.
                fn ($q) => $q->whereRaw("UPPER(REPLACE(zip_code, ' ', '')) = ?", [$postcode]),
            )
            ->where('status', '!=', Order::STATUS_CONCEPT)
            ->where(function ($q) use ($orderNumber) {
                $q->where(function ($q2) use ($orderNumber) {
                    $q2->where('invoice_id', $orderNumber)
                        ->whereNotIn('invoice_id', ['PROFORMA', 'RETURN']);
                })->orWhere('hash', $orderNumber);
            })
            ->latest('id')
            ->first();

        if (! $order) {
            $this->logEvent($conversation, 'order_verify_failed', $orderNumber, $email);

            return new OrderVerificationResult('not_found');
        }

        return new OrderVerificationResult('found', $order);
    }

    public static function normalizePostcode(?string $postcode): string
    {
        $postcode = strtoupper(preg_replace('/\s+/', '', (string) $postcode) ?? '');

        // Te zwak om iets te bewijzen: korter dan vijf tekens (een Belgische
        // "1000" past op duizenden orders) of met vreemde tekens.
        if (strlen($postcode) < 5 || ! preg_match('/^[A-Z0-9-]+$/', $postcode)) {
            return '';
        }

        return $postcode;
    }

    protected function ipBlocked(ChatConversation $conversation): bool
    {
        $max = (int) config('dashed-livechat.order_lookup_max_attempts_per_ip_per_hour', 10);

        return $max > 0 && RateLimiter::tooManyAttempts($this->ipKey($conversation), $max);
    }

    protected function ipKey(ChatConversation $conversation): string
    {
        // Zonder IP-hash een gedeelde sleutel: strenger, maar een nieuw gesprek
        // begint dan niet bij nul.
        return 'chat-order-lookup:'.($conversation->ip_hash ?: 'unknown');
    }

    public static function mask(?string $value): string
    {
        $value = (string) $value;
        if (mb_strlen($value) < 8) {
            return '****';
        }

        $tail = mb_substr($value, -4);

        return str_repeat('*', mb_strlen($value) - 4) . $tail;
    }

    protected function logEvent(ChatConversation $conversation, string $type, ?string $orderNumber, ?string $email): void
    {
        ChatEvent::create([
            'chat_conversation_id' => $conversation->id,
            'type' => $type,
            'payload' => [
                'order_number' => self::mask($orderNumber),
                'email' => self::mask($email),
            ],
        ]);
    }
}
