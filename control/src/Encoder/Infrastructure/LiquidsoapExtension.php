<?php

declare(strict_types=1);

namespace App\Encoder\Infrastructure;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Twig-Filter für Liquidsoap-Skripte. Texte aus Eingaben werden so geschrieben, dass sie das Skript nie verändern können.
 */
final class LiquidsoapExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('liq', self::literal(...)),
            new TwigFilter('liq_bool', static fn (bool $value): string => $value ? 'true' : 'false'),
            new TwigFilter('liq_float', static fn (int|float $value): string => rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.').'.'),
        ];
    }

    /**
     * Liquidsoap setzt in Zeichenketten „#{…}“ ein und kennt Escapes. Einfache Texte stehen lesbar im Skript,
     * alles andere als Base64, das erst zur Laufzeit entschlüsselt wird.
     */
    public static function literal(string $value): string
    {
        if (preg_match('~^[\p{L}\p{N} ._:/@,()!?&+=%*\-]*$~u', $value) === 1) {
            return '"'.$value.'"';
        }

        return 'string.base64.decode("'.base64_encode($value).'")';
    }
}
