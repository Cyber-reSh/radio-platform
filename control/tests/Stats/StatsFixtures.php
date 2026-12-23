<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Stats\Application\Aggregator;
use App\Stations\Domain\Station;
use Doctrine\DBAL\Connection;

/**
 * Erfundene Sitzungen mit von Hand gerechneten Werten (Ortszeit Europe/Berlin, im Dezember UTC+1):
 *
 * | Sitzung | Hörer | Beginn           | Ende             | Sekunden | Stream   | Weg     | Region             | Player | gezählt |
 * |---------|-------|------------------|------------------|----------|----------|---------|--------------------|--------|---------|
 * | A       | a     | 30.11. 23:50     | 01.12. 00:20     | 1800     | mp3      | web     | Mecklenburg-Vorp.  | VLC    | ja      |
 * | B       | b     | 01.12. 00:05     | 01.12. 00:35     | 1800     | aac-high | radiode | Schleswig-Holstein | Chrome | ja      |
 * | C       | a     | 01.12. 10:00     | 01.12. 11:30     | 5400     | mp3      | web     | Mecklenburg-Vorp.  | VLC    | ja      |
 * | D       | c     | 01.12. 10:15     | 01.12. 10:16     | 60       | mp3      | web     | Mecklenburg-Vorp.  | Chrome | ja      |
 * | E       | d     | 01.12. 10:00     | 01.12. 12:00     | 7200     | mp3      | web     | Mecklenburg-Vorp.  | –      | nein    |
 *
 * Am 01.12.: Sitzungen B, C, D = 3; Sekunden A 1200 + B 1800 + C 5400 + D 60 = 8460. Am 30.11.: A, 600 Sekunden.
 * Spitze 2 (00:05–00:20 A und B, 10:15–10:16 C und D). Einzelne Hörer am 01.12.: a, b, c = 3.
 */
trait StatsFixtures
{
    private function seedSessions(Station $station): void
    {
        $this->session($station, 'a', '2026-11-30 23:50:00', '2026-12-01 00:20:00', 'mp3', 'web', 'Mecklenburg-Vorpommern', 'VLC');
        $this->session($station, 'b', '2026-12-01 00:05:00', '2026-12-01 00:35:00', 'aac-high', 'radiode', 'Schleswig-Holstein', 'Chrome');
        $this->session($station, 'a', '2026-12-01 10:00:00', '2026-12-01 11:30:00', 'mp3', 'web', 'Mecklenburg-Vorpommern', 'VLC');
        $this->session($station, 'c', '2026-12-01 10:15:00', '2026-12-01 10:16:00', 'mp3', 'web', 'Mecklenburg-Vorpommern', 'Chrome');
        $this->session($station, 'd', '2026-12-01 10:00:00', '2026-12-01 12:00:00', 'mp3', 'web', 'Mecklenburg-Vorpommern', null, counted: false);
        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($station->id()->toRfc4122(), new \DateTimeImmutable('2026-11-30 23:00:00'), new \DateTimeImmutable('2026-12-01 12:00:00'));
        while ($aggregator->run() > 0) {
        }
    }

    private function session(Station $station, string $listener, string $start, string $end, string $stream, string $channel, string $region, ?string $player, bool $counted = true, ?string $device = null): void
    {
        $startedAt = new \DateTimeImmutable($start);
        $endedAt = new \DateTimeImmutable($end);
        $this->statsDb()->insert('stats_sessions', [
            'station_id' => $station->id()->toRfc4122(),
            'listener_key' => str_repeat($listener, 64),
            'started_at' => $startedAt->format('Y-m-d H:i:sP'),
            'ended_at' => $endedAt->format('Y-m-d H:i:sP'),
            'duration_seconds' => $endedAt->getTimestamp() - $startedAt->getTimestamp(),
            'country' => 'DE',
            'region' => $region,
            'channel' => $channel,
            'player' => $player,
            'device' => $device,
            'streams' => json_encode([$this->streamIdOf($station, $stream)], \JSON_THROW_ON_ERROR),
            'counted' => $counted ? 'true' : 'false',
            'excluded_reason' => $counted ? null : 'bot',
        ]);
    }

    private function streamIdOf(Station $station, string $slug): string
    {
        return (string) $this->statsDb()->fetchOne(
            'SELECT s.id FROM station_streams s JOIN stream_templates t ON t.id = s.template_id WHERE s.station_id = ? AND t.slug = ?',
            [$station->id()->toRfc4122(), $slug],
        );
    }

    private function statsDb(): Connection
    {
        return $this->service(Connection::class);
    }
}
