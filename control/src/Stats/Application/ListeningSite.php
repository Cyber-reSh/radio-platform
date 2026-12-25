<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;

/**
 * Name der Webseite, über die jemand hört. Der Player nennt sie selbst im Parameter `site`, denn sein eigenes Fenster
 * liegt auf einer Adresse der Plattform; sonst gilt der Referer. Behalten wird nur der Name: Pfad und Parameter einer
 * Adresse können Persönliches enthalten. Apps, Rechner im Haus und IP-Adressen sind keine Webseiten.
 */
final readonly class ListeningSite
{
    public const PARAMETER = 'site';
    /** Längster Hostname nach RFC 1035, zugleich die Breite der Spalte. */
    private const MAX_LENGTH = 253;

    public function __construct(private SettingsRegistry $settings)
    {
    }

    public function of(ParsedAccess $access): ?string
    {
        return $this->name($access->query[self::PARAMETER] ?? '') ?? $this->name(self::host($access->referer ?? ''));
    }

    private static function host(string $address): string
    {
        return preg_match('~^https?://~i', $address) === 1 ? (string) parse_url($address, \PHP_URL_HOST) : '';
    }

    private function name(string $host): ?string
    {
        $host = rtrim(mb_strtolower($host), '.');
        // Die Endung beginnt mit einem Buchstaben; damit fallen auch IP-Adressen heraus.
        if (\strlen($host) > self::MAX_LENGTH || preg_match('~^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$~', $host) !== 1) {
            return null;
        }
        [$first, $rest] = explode('.', $host, 2);
        if (str_contains($rest, '.') && \in_array($first, $this->settings->list('stats.site_prefixes'), true)) {
            $host = $rest;
        }
        $readable = idn_to_utf8($host, \IDNA_DEFAULT, \INTL_IDNA_VARIANT_UTS46);

        return $readable === false ? $host : $readable;
    }
}
