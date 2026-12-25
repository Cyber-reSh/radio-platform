<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Stats\Domain\ListeningSession;
use Doctrine\DBAL\Connection;

/**
 * Trägt die Stunden geänderter Sitzungen für die Verdichtung ein. Eine Sitzung wächst beim Zusammenfügen nur, deshalb
 * deckt ihr neuer Zeitraum auch die Stunden der aufgegangenen Sitzungen ab. Alle Stunden kommen sortiert in einer
 * Anweisung, damit zwei Worker beim Eintragen nicht übers Kreuz aufeinander warten.
 */
final readonly class DirtyHours
{
    public function __construct(private Connection $db)
    {
    }

    /** @param list<ListeningSession> $sessions */
    public function mark(array $sessions): void
    {
        $hours = [];
        foreach ($sessions as $session) {
            $start = intdiv($session->startedAt->getTimestamp(), 3600) * 3600;
            for ($hour = $start; $hour <= $session->endedAt->getTimestamp(); $hour += 3600) {
                $hours[$session->stationId."\n".$hour] = true;
            }
        }
        if ($hours === []) {
            return;
        }
        $stations = [];
        $starts = [];
        foreach (array_keys($hours) as $entry) {
            [$station, $hour] = explode("\n", (string) $entry, 2);
            $stations[] = $station;
            $starts[] = gmdate('Y-m-d H:i:s+00', (int) $hour);
        }
        $this->db->executeStatement(
            'INSERT INTO stats_dirty_hours (station_id, hour)
             SELECT s, h FROM unnest(?::uuid[], ?::timestamptz[]) AS t(s, h) ORDER BY s, h
             ON CONFLICT DO NOTHING',
            ['{'.implode(',', $stations).'}', '{'.implode(',', array_map(static fn (string $h): string => '"'.$h.'"', $starts)).'}'],
        );
    }
}
