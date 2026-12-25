<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Player\Application\PlayerSources;
use App\Settings\Application\SettingsRegistry;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Ordnet einen Abruf ein: Verbreitungsweg, Player, Gerät, Webseite und ob er zählt. Alle Regeln kommen aus den Einstellungen
 * (stats.platform_patterns, stats.player_patterns, stats.device_patterns, stats.bot_patterns, stats.bot_exceptions,
 * stats.excluded_asns, stats.excluded_networks); sie ändert nur der Betrieb.
 */
final readonly class Classifier
{
    public const EXCLUDED_BOT = 'bot';
    public const EXCLUDED_ASN = 'asn';
    public const EXCLUDED_NETWORK = 'network';

    public function __construct(private SettingsRegistry $settings, private PlayerSources $players, private ListeningSite $sites)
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
            site: $this->sites->of($access),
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
        // Vom Referer zählt nur der Name der Webseite; im Pfad oder in Parametern steht oft das Wort eines Verzeichnisses.
        $host = mb_strtolower((string) parse_url($access->referer ?? '', \PHP_URL_HOST));
        $match = self::firstMatch($this->settings->list('stats.platform_patterns'), $agent, $host);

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
        // Wörter, in denen ein Bot-Muster nur zufällig steckt, etwa der Handyhersteller Cubot.
        $checked = str_replace(array_map(mb_strtolower(...), $this->settings->list('stats.bot_exceptions')), ' ', $agent);
        foreach ($this->settings->list('stats.bot_patterns') as $pattern) {
            if ($pattern !== '' && str_contains($checked, mb_strtolower($pattern))) {
                return self::EXCLUDED_BOT;
            }
        }
        if ($asn !== null && \in_array((string) $asn, $this->settings->list('stats.excluded_asns'), true)) {
            return self::EXCLUDED_ASN;
        }

        return null;
    }

    /**
     * Einträge der Form „Name=muster1|muster2“; der erste Eintrag, bei dem ein Muster passt, gewinnt. Ein Muster besteht
     * aus Wörtern mit „+“ dazwischen, die alle vorkommen müssen; „!“ vor einem Wort heißt, dass es fehlen muss.
     *
     * @param list<string> $entries
     */
    private static function firstMatch(array $entries, string $agent, string $host = ''): ?string
    {
        if ($agent === '' && $host === '') {
            return null;
        }
        foreach ($entries as $entry) {
            [$name, $patterns] = array_pad(explode('=', $entry, 2), 2, '');
            foreach (explode('|', mb_strtolower($patterns)) as $pattern) {
                if ($pattern !== '' && self::matches($pattern, $agent, $host)) {
                    return $name;
                }
            }
        }

        return null;
    }

    private static function matches(string $pattern, string $agent, string $host): bool
    {
        foreach (explode('+', $pattern) as $word) {
            $forbidden = str_starts_with($word, '!');
            if (self::contains($forbidden ? substr($word, 1) : $word, $agent, $host) === $forbidden) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ein Wort in der Form eines Hostnamens (etwa radio.de) meint genau diese Webseite samt Unterdomains; sonst träfe es
     * auch jede Senderseite, deren Name so endet.
     */
    private static function contains(string $word, string $agent, string $host): bool
    {
        if (preg_match('~^(?:[a-z0-9-]+\.)+[a-z]{2,}$~', $word) !== 1) {
            return str_contains($host, $word) || str_contains($agent, $word);
        }

        return $host === $word || str_ends_with($host, '.'.$word)
            || preg_match('~(?<![a-z0-9.-])'.preg_quote($word, '~').'(?![a-z0-9-])~', $agent) === 1;
    }
}
