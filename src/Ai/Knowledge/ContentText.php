<?php

namespace Dashed\DashedLivechat\Ai\Knowledge;

/**
 * Leesbare tekst uit een veld dat een string, een vertaling of een array van
 * blokken kan zijn. Pagina's en artikelen hebben `content` als array (blokken,
 * TipTap-documenten); die als string plakken gaf "Array to string conversion"
 * en brak het indexeren van de hele site.
 *
 * Uit blokken nemen we alleen tekstachtige sleutels mee, zodat instellingen,
 * id's, kleuren en URL's niet in de kennisindex belanden.
 */
class ContentText
{
    public const TEXT_KEYS = [
        'title', 'heading', 'subtitle', 'intro', 'content', 'text', 'description',
        'excerpt', 'question', 'answer', 'body', 'name', 'label', 'quote',
    ];

    public static function from(mixed $value, int $maxLength = 20000): string
    {
        $parts = [];
        self::collect($value, $parts, true);

        $text = preg_replace('/\s+/u', ' ', implode("\n", $parts)) ?? '';

        return mb_substr(trim($text), 0, $maxLength);
    }

    /**
     * Een stuk van hooguit $length tekens rond het eerste woord uit de
     * zoekterm dat in de tekst voorkomt, anders het begin.
     */
    public static function snippet(string $text, string $term, int $length = 700): string
    {
        if (mb_strlen($text) <= $length) {
            return $text;
        }

        $position = null;
        $lower = mb_strtolower($text);
        foreach (preg_split('/\s+/u', mb_strtolower(trim($term)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strlen($word) < 3) {
                continue;
            }
            $found = mb_strpos($lower, $word);
            if ($found !== false && ($position === null || $found < $position)) {
                $position = $found;
            }
        }

        $start = max(0, ($position ?? 0) - intdiv($length, 3));

        return ($start > 0 ? '... ' : '') . trim(mb_substr($text, $start, $length)) . ' ...';
    }

    private static function collect(mixed $value, array &$parts, bool $textual): void
    {
        if (is_string($value)) {
            if ($textual) {
                $decoded = self::maybeJson($value);
                if (is_array($decoded)) {
                    self::collect($decoded, $parts, true);

                    return;
                }
                $plain = self::plain($value);
                if ($plain !== '') {
                    $parts[] = $plain;
                }
            }

            return;
        }

        if (! is_array($value)) {
            return;
        }

        // TipTap: {type: doc|paragraph|text, text, content: [...]}
        if (isset($value['type']) && is_string($value['type']) && (isset($value['text']) || isset($value['content']))) {
            if (isset($value['text']) && is_string($value['text'])) {
                $parts[] = self::plain($value['text']);
            }
            if (isset($value['content']) && is_array($value['content'])) {
                foreach ($value['content'] as $child) {
                    self::collect($child, $parts, true);
                }

                return;
            }
        }

        foreach ($value as $key => $child) {
            // Lijsten (blokken, vertalingen per taal) erven het tekstkarakter;
            // benoemde sleutels alleen als ze tekstachtig zijn of een blok-data dragen.
            $childTextual = is_int($key)
                ? $textual
                : (in_array($key, self::TEXT_KEYS, true) || in_array($key, ['data', 'blocks', 'items', 'faqs', 'questions', 'nl', 'en', 'de', 'fr'], true));

            if (is_string($child) && ! $childTextual) {
                continue;
            }

            self::collect($child, $parts, $childTextual);
        }
    }

    private static function maybeJson(string $value): mixed
    {
        $trim = ltrim($value);
        if ($trim === '' || ($trim[0] !== '{' && $trim[0] !== '[')) {
            return null;
        }

        return json_decode($value, true);
    }

    private static function plain(string $value): string
    {
        $value = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $value) ?? $value;
        $value = html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</li>'], [' <br', ' </p>', ' </li>'], $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim($value);
    }
}
