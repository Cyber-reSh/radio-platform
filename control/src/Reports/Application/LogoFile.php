<?php

declare(strict_types=1);

namespace App\Reports\Application;

use App\Shared\Application\ApiException;

/**
 * Prüft ein hochgeladenes Logo: PNG oder SVG bis reports.logo_max_bytes. SVG ohne Skripte, Ereignis-Attribute,
 * eingebettete Fremdinhalte und Entitäten, weil das Logo auch im Browser und in geteilten Berichten erscheint.
 */
final class LogoFile
{
    /** Elemente, die im Logo nie vorkommen dürfen, gleich mit welchem Namensraum-Präfix. */
    private const FORBIDDEN_ELEMENTS = ['script', 'foreignobject', 'iframe', 'object', 'embed', 'handler', 'listener', 'animate', 'set', 'animatetransform', 'animatemotion'];

    /** @return string Medientyp image/png oder image/svg+xml */
    public static function check(string $data, int $maxBytes): string
    {
        if ($data === '') {
            throw ApiException::invalid('Die Datei ist leer. Wähle ein Logo als PNG oder SVG.', ['logo' => 'Leere Datei.']);
        }
        if (\strlen($data) > $maxBytes) {
            throw ApiException::invalid(\sprintf('Das Logo ist %s KB groß, erlaubt sind höchstens %s KB (Einstellung „reports.logo_max_bytes“). Verkleinere die Datei.', number_format(\strlen($data) / 1024, 0, ',', '.'), number_format($maxBytes / 1024, 0, ',', '.')), ['logo' => 'Datei zu groß.']);
        }
        if (str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
            if (@getimagesizefromstring($data) === false) {
                throw ApiException::invalid('Die PNG-Datei lässt sich nicht lesen. Speichere das Logo neu als PNG und lade es noch einmal hoch.', ['logo' => 'PNG beschädigt.']);
            }

            return 'image/png';
        }
        $text = ltrim($data, "\xEF\xBB\xBF \t\r\n");
        if (str_starts_with($text, '<?xml') || str_starts_with($text, '<svg') || str_starts_with($text, '<!--')) {
            self::checkSvg($text);

            return 'image/svg+xml';
        }

        throw ApiException::invalid('Das Logo muss eine PNG- oder SVG-Datei sein. Andere Formate wie JPG oder PDF bitte vorher umwandeln.', ['logo' => 'Nur PNG oder SVG.']);
    }

    private static function checkSvg(string $svg): void
    {
        $forbidden = '~<!ENTITY|<!DOCTYPE|<script|<foreignObject|<iframe|<object|<embed|\son[a-z]+\s*=|javascript:|(?:xlink:)?href\s*=\s*["\'](?!#|data:image/(?:png|jpeg);)~i';
        if (preg_match($forbidden, $svg) === 1) {
            throw self::unsafe();
        }
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $loaded = $document->loadXML($svg, \LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || $document->documentElement?->localName !== 'svg') {
            throw ApiException::invalid('Die SVG-Datei lässt sich nicht lesen. Speichere das Logo neu als SVG oder nimm ein PNG.', ['logo' => 'SVG beschädigt.']);
        }
        // Zweite Schicht auf dem gelesenen Dokument: unabhängig vom Namensraum-Präfix (<s:script ...>) (Issue 65).
        foreach ($document->getElementsByTagName('*') as $element) {
            if (\in_array(strtolower((string) $element->localName), self::FORBIDDEN_ELEMENTS, true)) {
                throw self::unsafe();
            }
            foreach ($element->attributes ?? [] as $attribute) {
                $name = strtolower((string) $attribute->localName);
                if (str_starts_with($name, 'on') || ($name === 'href' && preg_match('~^\s*(#|data:image/(?:png|jpeg);)~i', $attribute->value) !== 1)) {
                    throw self::unsafe();
                }
            }
        }
    }

    private static function unsafe(): ApiException
    {
        return ApiException::invalid('Das SVG enthält Skripte, Verweise nach außen oder eingebettete Fremdinhalte. Exportiere das Logo als einfaches SVG ohne diese Teile oder nimm ein PNG.', ['logo' => 'SVG mit unerlaubtem Inhalt.']);
    }
}
