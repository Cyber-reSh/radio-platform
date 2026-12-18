<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Player\Application\PlayerSources;
use App\Settings\Application\SettingsRegistry;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Ordnet einen Abruf ein: Verbreitungsweg, Player, Gerät und ob er zählt. Alle Regeln kommen aus den Einstellungen
 * (stats.platform_patterns, stats.player_patterns, stats.device_patterns, stats.bot_patterns, stats.excluded_asns,
 * stats.excluded_networks); sie ändert nur der Betrieb.
 */
final readonly class Classifier
{
    public const EXCLUDED_BOT = 'bot';
    public const EXCLUDED_ASN = 'asn';
    public const EXCLUDED_NETWORK = 'network';

    public function __construct(private SettingsRegistry $settings, private PlayerSources $players)
    {
    }

    public function classify(ParsedAccess $access, GeoResult $geo): Classification
    {
        $agent = mb_strtolower($access->userAgent ?? '');

        return new Classification(
            channel: $this->channel($access, $agent),
            player: self::firstMatch($this->settings->list('stats.player_patterns'), $agent),
            device: self::firstMatch($this->settings->list('stats.device_patterns'), $agent),
            excludedReason: $this->excluded($access, $geo, $agent),
        );
    }

    private function channel(ParsedAccess $access, string $agent): string
    {
        $known = [];
        foreach ($this->settings->list('distribution.channels') as $entry) {
            $known[explode('=', $entry, 2)[0]] = true;
        }
        $src = mb_strtolower($access->query['src'] ?? '');
        if ($src !== '' && (isset($known[$src]) || $this->players->has($src))) {
            return $src;
        }
        $haystack = mb_strtolower($access->referer ?? '')."\n".$agent;
        $match = self::firstMatch($this->settings->list('stats.platform_patterns'), $haystack);

        return $match ?? $this->settings->string('stats.default_channel');
    }

    private function excluded(ParsedAccess $access, GeoResult $geo, string $agent): ?string
    {
        $reason = $this->excludedByAgentOrAsn($agent, $geo->asn);
        if ($reason !== null) {
            return $reason;
        }
        $networks = $this->settings->list('stats.excluded_networks');
        if ($networks !== [] && IpUtils::checkIp($access->ip, $networks)) {
            return self::EXCLUDED_NETWORK;
        }

        return null;
    }

    /**
     * Filter, die sich ohne IP-Adresse prüfen lassen: Bots am User-Agent und Netzbetreiber. Für das Neurechnen einer
     * Fassung aus gespeicherten Sitzungen.
     */
    public function excludedByAgentOrAsn(?string $userAgent, ?int $asn): ?string
    {
        $agent = mb_strtolower($userAgent ?? '');
        if ($agent === '' && $this->settings->get('stats.exclude_missing_user_agent') === true) {
            return self::EXCLUDED_BOT;
        }
        foreach ($this->settings->list('stats.bot_patterns') as $pattern) {
            if ($pattern !== '' && str_contains($agent, mb_strtolower($pattern))) {
                return self::EXCLUDED_BOT;
            }
        }
        if ($asn !== null && \in_array((string) $asn, $this->settings->list('stats.excluded_asns'), true)) {
            return self::EXCLUDED_ASN;
        }

        return null;
    }

    /**
     * Einträge der Form „Name=muster1|muster2“; der erste Eintrag, dessen Muster im Text vorkommt, gewinnt.
     *
     * @param list<string> $entries
     */
    private static function firstMatch(array $entries, string $haystack): ?string
    {
        if ($haystack === '' || $haystack === "\n") {
            return null;
        }
        foreach ($entries as $entry) {
            [$name, $patterns] = array_pad(explode('=', $entry, 2), 2, '');
            foreach (explode('|', $patterns) as $pattern) {
                if ($pattern !== '' && str_contains($haystack, mb_strtolower($pattern))) {
                    return $name;
                }
            }
        }

        return null;
    }
}
