<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Stats\Application\OverlapQuery;
use App\Stats\Application\StatsFilter;
use App\Tests\Support\ApiTestCase;

/** Sitzungen in beliebigen Fenstern, auch ungeordnet, ineinander, doppelt und leer. */
final class OverlapQueryTest extends ApiTestCase
{
    use StatsFixtures;

    private const WINDOWS = [
        'mittags' => ['2026-12-01 10:15:00', '2026-12-01 10:30:00'],
        'über Mitternacht' => ['2026-11-30 23:00:00', '2026-12-01 01:00:00'],
        'ganzer Tag' => ['2026-12-01 00:00:00', '2026-12-02 00:00:00'],
        'darin' => ['2026-12-01 00:10:00', '2026-12-01 00:30:00'],
        'niemand' => ['2026-12-01 05:00:00', '2026-12-01 06:00:00'],
        'ab Ende von A' => ['2026-12-01 11:30:00', '2026-12-01 12:00:00'],
        'mittags noch einmal' => ['2026-12-01 10:15:00', '2026-12-01 10:30:00'],
    ];

    public function testWindowsInAnyOrder(): void
    {
        $station = $this->createStation('visador');
        $this->seedSessions($station);
        $filter = static fn (?string $stream = null, ?string $channel = null): StatsFilter => new StatsFilter(
            $station->id()->toRfc4122(), new \DateTimeImmutable('2026-11-30'), new \DateTimeImmutable('2026-12-02'), $stream, $channel);

        // [begonnen, gelaufen, Sekunden, einzelne Hörer]; D zählt nie, A hört zweimal.
        self::assertSame([
            'mittags' => [1, 2, 960, 2],
            'über Mitternacht' => [2, 2, 3600, 2],
            'ganzer Tag' => [3, 4, 8460, 3],
            'darin' => [0, 2, 1800, 2],
            'niemand' => [0, 0, 0, 0],
            'ab Ende von A' => [0, 0, 0, 0],
            'mittags noch einmal' => [1, 2, 960, 2],
        ], $this->measure($filter()));
        self::assertSame([
            'mittags' => [0, 0, 0, 0],
            'über Mitternacht' => [1, 1, 1800, 1],
            'ganzer Tag' => [1, 1, 1800, 1],
            'darin' => [0, 1, 1200, 1],
            'niemand' => [0, 0, 0, 0],
            'ab Ende von A' => [0, 0, 0, 0],
            'mittags noch einmal' => [0, 0, 0, 0],
        ], $this->measure($filter(channel: 'radiode')));
        self::assertSame($this->measure($filter(channel: 'radiode')), $this->measure($filter($this->streamIdOf($station, 'aac-high'))));
        self::assertSame([], $this->service(OverlapQuery::class)->measure($filter(), []));
    }

    /** @return array<string, list<int>> */
    private function measure(StatsFilter $filter): array
    {
        $windows = array_map(static fn (array $w): array => [(new \DateTimeImmutable($w[0]))->getTimestamp(), (new \DateTimeImmutable($w[1]))->getTimestamp()], array_values(self::WINDOWS));

        return array_combine(array_keys(self::WINDOWS), array_map(
            static fn (array $m): array => [$m['sessions'], $m['active'], $m['seconds'], $m['listeners']],
            $this->service(OverlapQuery::class)->measure($filter, $windows),
        ));
    }
}
