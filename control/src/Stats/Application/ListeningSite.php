<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;

/**
 * Name der Webseite, über die jemand hört. Der Player nennt sie selbst im Parameter `site`, denn sein eigenes Fenster
 * liegt auf einer Adresse der Plattform; sonst gilt der Referer. Behalten wird nur der Name: Pfad und Parameter einer
 * Adresse können Persönliches enthalten. Apps, Rechner im Haus und IP-Adressen sind keine Webseiten, ebenso die
 * Hörer-Adressen: Dort liegt das Fenster des Players, wenn es ohne Webseite geöffnet wurde.
 */
final readonly class ListeningSite
{
    public const PARAMETER = 'site';
    /** Längster Hostname nach RFC 1035, zugleich die Breite der Spalte. */
    private const MAX_LENGTH = 253;

    public function __construct(private SettingsRegistry $settings, private PlatformConfig $platform)
    {
    }

    public function of(ParsedAccess $access): ?string
    {
        return $this->name($access->query[self::PARAMETER] ?? '', $access->host) ?? $this->name(self::host($access->referer ?? ''), $access->host);
    }

    private static function host(string $address): string
    {
        return preg_match('~^https?://~i', $address) === 1 ? (string) parse_url($address, \PHP_URL_HOST) : '';
    }

    private function name(string $host, string $listenerHost): ?string
    {
        $host = rtrim(mb_strtolower($host), '.');
        if ($host === mb_strtolower($listenerHost) || $this->platform->stationSlugFromOutHost($host) !== null) {
            return null;
        }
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
