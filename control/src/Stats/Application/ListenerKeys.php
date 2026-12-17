<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Shared\Infrastructure\Crypto;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Hörer-Schlüssel: HMAC-SHA256 aus Adresse und User-Agent mit dem Schlüssel des Kalendermonats (Zeitzone der Plattform).
 * Innerhalb eines Monats bekommt derselbe Hörer denselben Schlüssel; über die Grenze hinweg absichtlich nicht.
 * Ist der Schlüssel eines Monats schon gelöscht (Zeitraum abgeschlossen), bekommt jede Verbindung einen zufälligen
 * Schlüssel: Sie zählt, lässt sich aber keinem Hörer mehr zuordnen.
 */
final class ListenerKeys
{
    /** @var array<string, string|false> Monat => Schlüssel, false nach dem Löschen */
    private array $secrets = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Crypto $crypto,
        private readonly ClockInterface $clock,
    ) {
    }

    public function keyFor(string $ip, ?string $userAgent, \DateTimeImmutable $at): string
    {
        $secret = $this->secret(self::period($at));
        if ($secret === false) {
            return bin2hex(random_bytes(32));
        }

        return hash_hmac('sha256', $ip."\n".($userAgent ?? ''), $secret);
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

    private function secret(string $period): string|false
    {
        if (\array_key_exists($period, $this->secrets)) {
            return $this->secrets[$period];
        }
        $db = $this->em->getConnection();
        // Gleichzeitige Worker: ON CONFLICT lässt den ersten Schlüssel gelten, ohne die Transaktion abzubrechen.
        $db->executeStatement(
            'INSERT INTO stats_listener_keys (id, period, secret, created_at) VALUES (?, ?, ?, ?) ON CONFLICT (period) DO NOTHING',
            [Uuid::v7()->toRfc4122(), $period, $this->crypto->encrypt(random_bytes(32)), $this->clock->now()->format('Y-m-d H:i:sP')],
        );
        $encrypted = $db->fetchOne('SELECT secret FROM stats_listener_keys WHERE period = ?', [$period]);

        return $this->secrets[$period] = (\is_string($encrypted) ? $this->crypto->decrypt($encrypted) : false);
    }
}
