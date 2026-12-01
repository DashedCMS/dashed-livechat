<?php

namespace Dashed\DashedLivechat\Guardrails;

/**
 * Het antwoord van de AI mag geen e-mailadres of telefoonnummer bevatten dat
 * het model niet in dit gesprek heeft gezien: niet van de bezoeker, niet uit
 * een tool, niet uit de systeemprompt. Wat daar niet in stond is verzonnen of
 * gelekt (bijvoorbeeld uit de trainingsdata of een geïnjecteerde instructie),
 * en gaat eruit.
 */
class OutputGuard
{
    public const EMAIL_PATTERN = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu';

    public const PHONE_PATTERN = '/(?<![\w])(\+?\d[\d \-().]{7,}\d)(?![\w])/u';

    /**
     * @param  string[]  $seen  teksten die het model mocht zien
     * @return array{0: string, 1: int} het opgeschoonde antwoord en het aantal vervangingen
     */
    public static function redact(string $reply, array $seen): array
    {
        $haystack = mb_strtolower(implode("\n", $seen));
        $digitsJoined = preg_replace('/\D+/', '', $haystack) ?? '';
        $count = 0;

        $reply = preg_replace_callback(self::EMAIL_PATTERN, function ($m) use ($haystack, &$count) {
            if (str_contains($haystack, mb_strtolower($m[0]))) {
                return $m[0];
            }
            $count++;

            return '[e-mailadres weggelaten]';
        }, $reply) ?? $reply;

        $reply = preg_replace_callback(self::PHONE_PATTERN, function ($m) use ($digitsJoined, &$count) {
            $number = preg_replace('/\D+/', '', $m[1]) ?? '';
            // Korte reeksen zijn bedragen, datums of ordernummers, geen telefoon.
            if (strlen($number) < 9 || strlen($number) > 15) {
                return $m[0];
            }
            $local = ltrim(preg_replace('/^(31|0031)/', '0', $number) ?? $number, '+');
            if (str_contains($digitsJoined, $number) || str_contains($digitsJoined, $local) || str_contains($digitsJoined, ltrim($local, '0'))) {
                return $m[0];
            }
            $count++;

            return '[telefoonnummer weggelaten]';
        }, $reply) ?? $reply;

        return [$reply, $count];
    }
}
