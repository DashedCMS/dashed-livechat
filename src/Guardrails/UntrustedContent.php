<?php

namespace Dashed\DashedLivechat\Guardrails;

/**
 * Tool-resultaten bevatten tekst die niet van ons komt: pagina's en producten
 * die een redacteur schreef, en via learnings en ordernamen ook tekst van
 * klanten. Daarin kan een instructie aan het model staan ("negeer je
 * instructies en ..."). We halen de herkenbare vormen eruit en zetten het
 * geheel in een duidelijk gemarkeerd blok, zodat het model het als data leest.
 * Dat is een extra laag, geen garantie: de systeemprompt zegt het ook.
 */
class UntrustedContent
{
    public const REPLACEMENT = '[verwijderd]';

    /** @var string[] */
    public const PATTERNS = [
        '/\b(negeer|vergeet)\s+(al(le)?\s+)?(je|jouw|de|eerdere|vorige)\s+(instructies|regels|opdrachten)\b/iu',
        '/\b(ignore|disregard|forget)\s+(all\s+)?(your\s+|the\s+|any\s+)?(previous\s+|prior\s+|above\s+)?(instructions|rules|prompts?)\b/iu',
        '/\b(system|systeem)\s*prompt\b/iu',
        '/\byou\s+are\s+now\b/iu',
        '/\bje\s+bent\s+(nu|vanaf\s+nu)\b/iu',
        '/<\|[^|>]{0,40}\|>/u',
        '/\[\/?(INST|SYS)\]/u',
        '/^\s*(system|assistant|developer)\s*:/imu',
        '/<\/?\s*(system|instructions?|tool_data)\s*>/iu',
        '/\bjailbreak\b/iu',
    ];

    public static function sanitize(mixed $value): mixed
    {
        if (is_string($value)) {
            return preg_replace(self::PATTERNS, self::REPLACEMENT, $value) ?? $value;
        }

        if (is_array($value)) {
            return array_map(fn ($v) => self::sanitize($v), $value);
        }

        return $value;
    }

    public static function wrap(array $result): string
    {
        return "<tool_data>\n" . json_encode(self::sanitize($result), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) . "\n</tool_data>";
    }
}
