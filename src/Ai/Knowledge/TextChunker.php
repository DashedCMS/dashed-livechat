<?php

namespace Dashed\DashedLivechat\Ai\Knowledge;

/**
 * Knipt tekst in stukken van ongeveer $size tekens op zinsgrenzen, met wat
 * overlap, zodat een antwoord dat over twee stukken valt in allebei half
 * staat in plaats van in geen van beide. Een zin langer dan $size wordt op
 * woordgrenzen gesplitst.
 */
class TextChunker
{
    /** @return string[] */
    public static function chunk(string $text, int $size = 900, int $overlap = 150): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            return [];
        }
        if (mb_strlen($text) <= $size) {
            return [$text];
        }

        $sentences = [];
        foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [$text] as $sentence) {
            if (mb_strlen($sentence) <= $size) {
                $sentences[] = $sentence;

                continue;
            }
            $piece = '';
            foreach (explode(' ', $sentence) as $word) {
                if ($piece !== '' && mb_strlen($piece) + 1 + mb_strlen($word) > $size) {
                    $sentences[] = $piece;
                    $piece = '';
                }
                $piece = $piece === '' ? mb_substr($word, 0, $size) : $piece . ' ' . $word;
            }
            if ($piece !== '') {
                $sentences[] = $piece;
            }
        }

        $chunks = [];
        $current = [];
        $length = 0;
        foreach ($sentences as $sentence) {
            $add = mb_strlen($sentence) + ($current ? 1 : 0);
            if ($current && $length + $add > $size) {
                $chunks[] = implode(' ', $current);

                // Overlap: de laatste zinnen van het vorige stuk gaan mee.
                $carry = [];
                $carryLength = 0;
                foreach (array_reverse($current) as $previous) {
                    if ($carryLength + mb_strlen($previous) > $overlap) {
                        break;
                    }
                    array_unshift($carry, $previous);
                    $carryLength += mb_strlen($previous) + 1;
                }
                $current = $carry;
                $length = max(0, $carryLength - 1);
                $add = mb_strlen($sentence) + ($current ? 1 : 0);
            }
            $current[] = $sentence;
            $length += $add;
        }
        if ($current) {
            $chunks[] = implode(' ', $current);
        }

        return $chunks;
    }
}
