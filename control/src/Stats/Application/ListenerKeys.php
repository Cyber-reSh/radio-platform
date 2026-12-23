<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Infrastructure\Crypto;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Hörer-Schlüssel: HMAC-SHA256 aus Adresse und User-Agent mit dem Schlüssel des Kalendermonats (Zeitzone der Plattform).
 * Innerhalb eines Monats bekommt derselbe Hörer denselben Schlüssel; über die Grenze hinweg absichtlich nicht.
 * Ist der Schlüssel eines Monats schon gelöscht (Zeitraum abgeschlossen), bekommt jede Verbindung einen zufälligen
 * Schlüssel: Sie zählt, lässt sich aber keinem Hörer mehr zuordnen.
 *
 * Von einer IPv6-Adresse geht nur das Netz des Anschlusses ein (Einstellung „stats.ipv6_prefix_bits“). Den hinteren Teil
 * wechseln Geräte meist täglich; mit der vollen Adresse zählte derselbe Hörer jeden Tag neu. Die Länge steht beim
 * Schlüssel des Monats, damit ein Monat durchgehend nach einer Regel zählt; eine Änderung gilt ab dem nächsten.
 */
final class ListenerKeys
{
    private const IPV4_IN_IPV6 = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /** @var array<string, array{secret: string, bits: ?int}|false> Monat => Schlüssel und IPv6-Netzlänge, false nach dem Löschen */
    private array $secrets = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Crypto $crypto,
        private readonly ClockInterface $clock,
        private readonly SettingsRegistry $settings,
    ) {
    }

    public function keyFor(string $ip, ?string $userAgent, \DateTimeImmutable $at): string
    {
        $key = $this->secret(self::period($at));
        if ($key === false) {
            return bin2hex(random_bytes(32));
        }

        return hash_hmac('sha256', self::network($ip, $key['bits'])."\n".($userAgent ?? ''), $key['secret']);
    }

    /** Netz des Anschlusses bei IPv6, sonst die Adresse. Ohne Länge (Monate von vor dieser Regel) bleibt sie, wie sie ist. */
    private static function network(string $ip, ?int $bits): string
    {
        $packed = $bits === null ? false : inet_pton($ip);
        if ($packed === false || \strlen($packed) !== 16) {
            return $ip;
        }
        if (str_starts_with($packed, self::IPV4_IN_IPV6)) {
            return (string) inet_ntop(substr($packed, 12));
        }
        $mask = str_pad(str_repeat("\xff", intdiv($bits, 8)).($bits % 8 > 0 ? \chr(0xFF << (8 - $bits % 8) & 0xFF) : ''), 16, "\0");

        return inet_ntop($packed & $mask).'/'.$bits;
    }

    public static function period(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m');
    }

    /** Vergisst die gelesenen Schlüssel, damit lange laufende Worker gelöschte Zeiträume sehen. */
    public function reset(): void
    {
        $this->secrets = [];
    }

    /** @return array{secret: string, bits: ?int}|false */
    private function secret(string $period): array|false
    {
        if (\array_key_exists($period, $this->secrets)) {
            return $this->secrets[$period];
        }
        $db = $this->em->getConnection();
        // Gleichzeitige Worker: ON CONFLICT lässt den ersten Schlüssel gelten, ohne die Transaktion abzubrechen.
        $db->executeStatement(
            'INSERT INTO stats_listener_keys (id, period, secret, created_at, ipv6_prefix_bits) VALUES (?, ?, ?, ?, ?) ON CONFLICT (period) DO NOTHING',
            [Uuid::v7()->toRfc4122(), $period, $this->crypto->encrypt(random_bytes(32)), $this->clock->now()->format('Y-m-d H:i:sP'), $this->settings->int('stats.ipv6_prefix_bits')],
        );
        $row = $db->fetchAssociative('SELECT secret, ipv6_prefix_bits FROM stats_listener_keys WHERE period = ?', [$period]);

        return $this->secrets[$period] = \is_string($row['secret'] ?? null)
            ? ['secret' => $this->crypto->decrypt($row['secret']), 'bits' => $row['ipv6_prefix_bits'] === null ? null : (int) $row['ipv6_prefix_bits']]
            : false;
    }
}
