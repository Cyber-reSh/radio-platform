<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use Doctrine\DBAL\Connection;

/**
 * Wendet die aktuellen Zählregeln auf gespeicherte Sitzungen eines Zeitraums an und rechnet die Verdichtung neu, etwa
 * vor einer neuen Fassung. Neu geprüft werden Mindestdauer, Bot-Muster, fehlender User-Agent und Netzbetreiber.
 * Ausschlüsse über eigene Prüfnetze bleiben, weil die Adressen nicht gespeichert sind; eine geänderte Lücke für das
 * Zusammenfassen gilt für neue Daten.
 */
final readonly class Recount
{
    public function __construct(
        private Connection $db,
        private Classifier $classifier,
        private Aggregator $aggregator,
        private SettingsRegistry $settings,
    ) {
    }

    /** @return int Zahl der geänderten Sitzungen */
    public function run(string $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $minimum = $this->settings->int('stats.min_session_duration');
        $changed = 0;
        $latestEnd = $to;
        $sessions = $this->db->fetchAllAssociative(
            'SELECT id, started_at, ended_at, duration_seconds, user_agent, asn, excluded_reason, counted FROM stats_sessions
              WHERE station_id = ? AND started_at >= ? AND started_at < ?',
            [$stationId, $from->format('Y-m-d H:i:sP'), $to->format('Y-m-d H:i:sP')],
        );
        foreach ($sessions as $row) {
            $reason = $row['excluded_reason'] === Classifier::EXCLUDED_NETWORK
                ? Classifier::EXCLUDED_NETWORK
                : $this->classifier->excludedByAgentOrAsn($row['user_agent'] === null ? null : (string) $row['user_agent'], $row['asn'] === null ? null : (int) $row['asn']);
            $counted = $reason === null && (int) $row['duration_seconds'] >= $minimum;
            if ($reason !== $row['excluded_reason'] || $counted !== (bool) $row['counted']) {
                $this->db->executeStatement(
                    'UPDATE stats_sessions SET excluded_reason = ?, counted = ? WHERE id = ? AND started_at = ?',
                    [$reason, $counted ? 'true' : 'false', $row['id'], $row['started_at']],
                );
                ++$changed;
            }
            $latestEnd = max($latestEnd, new \DateTimeImmutable((string) $row['ended_at']));
        }
        $this->aggregator->markRange($stationId, $from, $latestEnd);
        while ($this->aggregator->run() > 0) {
        }

        return $changed;
    }
}
