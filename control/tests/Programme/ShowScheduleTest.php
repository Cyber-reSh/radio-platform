<?php

declare(strict_types=1);

namespace App\Tests\Programme;

use App\Accounts\Domain\Membership;
use App\Encoder\Domain\TrackPlay;
use App\Programme\Application\ShowSchedule;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Stats\Application\KpiQuery;
use App\Stats\Application\StatsFilter;
use App\Stats\Application\TrackStats;
use App\Tests\Stats\StatsFixtures;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class ShowScheduleTest extends ApiTestCase
{
    use StatsFixtures;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
        $this->login($this->createUser());
    }

    public function testSlotAcrossMidnight(): void
    {
        // Montag, 30.11.2026, 23:00 bis Dienstag 01:00.
        $this->createShow('Nachtschicht', [['weekday' => 1, 'start' => '23:00', 'end' => '01:00']]);
        $occurrences = $this->schedule()->occurrences($this->stationId(), new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-02'));
        self::assertCount(1, $occurrences, 'Die Sendung vom Vortag reicht in den 01.12. hinein');
        self::assertSame('2026-11-30T23:00:00+01:00', $occurrences[0]->start->format(\DATE_ATOM));
        self::assertSame('2026-12-01T01:00:00+01:00', $occurrences[0]->end->format(\DATE_ATOM));

        $week = $this->json('GET', '/api/stations/visador/programme?from=2026-11-30&to=2026-12-06');
        $this->assertStatus(200);
        self::assertIsArray($week);
        self::assertCount(1, $week['occurrences']);
    }

    public function testSlotValidityLimitsDays(): void
    {
        $this->createShow('Frühstück', [['weekday' => 2, 'start' => '06:00', 'end' => '10:00', 'valid_from' => '2026-12-08']]);
        $starts = array_map(
            static fn ($o): string => $o->start->format('Y-m-d'),
            $this->schedule()->occurrences($this->stationId(), new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-16')),
        );
        self::assertSame(['2026-12-08', '2026-12-15'], $starts);
    }

    public function testExceptionReplacesSlot(): void
    {
        $show = $this->createShow('Frühstück', [['weekday' => 2, 'start' => '06:00', 'end' => '10:00']]);
        $this->json('POST', '/api/stations/visador/shows/'.$show['id'].'/exceptions', ['cancelled_date' => '2026-12-08', 'start' => '2026-12-08T08:00', 'end' => '2026-12-08T12:00', 'note' => 'Sondersendung']);
        $this->assertStatus(201);
        $this->json('POST', '/api/stations/visador/shows/'.$show['id'].'/exceptions', ['cancelled_date' => '2026-12-15']);
        $this->assertStatus(201);

        $occurrences = $this->schedule()->occurrences($this->stationId(), new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-16'));
        self::assertSame(
            ['2026-12-01 06:00–10:00', '2026-12-08 08:00–12:00'],
            array_map(static fn ($o): string => $o->start->format('Y-m-d H:i').'–'.$o->end->format('H:i'), $occurrences),
        );

        $data = $this->json('GET', '/api/stations/visador/shows');
        self::assertIsArray($data);
        self::assertSame(['moved', 'cancelled'], array_column($data['shows'][0]['exceptions'], 'kind'));
    }

    /** Issue 180: Der Player nennt die laufende und die nächste Sendung. */
    public function testNowAndNext(): void
    {
        // Dienstag, 01.12.2026.
        $this->createShow('Frühstück', [['weekday' => 2, 'start' => '06:00', 'end' => '10:00']]);
        $this->createShow('Vormittag', [['weekday' => 2, 'start' => '10:00', 'end' => '12:00']]);
        $this->createShow('Nachtschicht', [['weekday' => 2, 'start' => '22:00', 'end' => '02:00']]);
        $expected = [
            '2026-12-01 05:59:59' => [null, 'Frühstück'],
            '2026-12-01 09:59:59' => ['Frühstück', 'Vormittag'],
            '2026-12-01 10:00:00' => ['Vormittag', 'Nachtschicht'],
            // Lücke im Plan: Es läuft keine Sendung.
            '2026-12-01 15:00:00' => [null, 'Nachtschicht'],
            '2026-12-02 01:59:59' => ['Nachtschicht', null],
            '2026-12-02 02:00:00' => [null, null],
        ];
        foreach ($expected as $time => [$current, $next]) {
            $found = $this->schedule()->nowAndNext($this->stationId(), new \DateTimeImmutable($time), 24);
            self::assertSame([$current, $next], [$found['now']?->name, $found['next']?->name], $time);
        }
        self::assertSame('Frühstück', $this->schedule()->nowAndNext($this->stationId(), new \DateTimeImmutable('2026-12-02 03:00:00'), 168)['next']?->name, 'Mit einer Woche Vorschau');
    }

    /** Eine Sondersendung läuft in eine regelmäßige Sendung hinein: Die später begonnene gilt. */
    public function testSpecialShowWinsOverTheRegularOne(): void
    {
        $this->createShow('Nachmittag', [['weekday' => 2, 'start' => '14:00', 'end' => '18:00']]);
        $special = $this->createShow('Pokalspiel', []);
        $this->json('POST', '/api/stations/visador/shows/'.$special['id'].'/exceptions', ['start' => '2026-12-01T15:00', 'end' => '2026-12-01T17:00']);
        $this->assertStatus(201);
        foreach (['14:30' => 'Nachmittag', '15:00' => 'Pokalspiel', '17:00' => 'Nachmittag'] as $time => $name) {
            self::assertSame($name, $this->schedule()->nowAndNext($this->stationId(), new \DateTimeImmutable('2026-12-01 '.$time), 24)['now']?->name, $time);
        }
    }

    /** Sonntag, 28.03.2027: Auf 02:00 folgt 03:00. Sonntag, 25.10.2026: Die Stunde ab 02:00 kommt zweimal. */
    public function testClockChange(): void
    {
        $this->createShow('Nachtclub', [['weekday' => 7, 'start' => '00:00', 'end' => '02:00']]);
        $this->createShow('Ausgefallen', [['weekday' => 7, 'start' => '02:00', 'end' => '03:00']]);
        $this->createShow('Verkehrt', [['weekday' => 7, 'start' => '02:30', 'end' => '03:00', 'valid_from' => '2027-01-01']]);
        $this->createShow('Morgenlicht', [['weekday' => 7, 'start' => '03:00', 'end' => '06:00']]);

        $spring = $this->schedule()->occurrences($this->stationId(), new \DateTimeImmutable('2027-03-28'), new \DateTimeImmutable('2027-03-29'));
        self::assertSame(['Nachtclub', 'Morgenlicht'], array_map(static fn ($o): string => $o->name, $spring), 'Die übersprungene Stunde hat keine Sendung');
        self::assertSame('Morgenlicht', $this->schedule()->nowAndNext($this->stationId(), new \DateTimeImmutable('2027-03-28T03:00:00+02:00'), 24)['now']?->name);

        $autumn = $this->schedule()->nowAndNext($this->stationId(), new \DateTimeImmutable('2026-10-25T02:10:00+01:00'), 24)['now'];
        self::assertSame('Ausgefallen', $autumn?->name, 'In der wiederholten Stunde läuft die Sendung weiter');
        self::assertSame(['2026-10-25T02:00:00+02:00', '2026-10-25T03:00:00+01:00'], [$autumn->start->format(\DATE_ATOM), $autumn->end->format(\DATE_ATOM)]);
    }

    public function testKpisPerShowUseTheSchedule(): void
    {
        $this->seedSessions($this->station);
        // Dienstag, 01.12.: 00:00–00:30 (A 1200 s, B 1500 s) und 10:00–11:00 (C 3600 s, D 60 s).
        $this->createShow('Mitternacht', [['weekday' => 2, 'start' => '00:00', 'end' => '00:30']]);
        $this->createShow('Vormittag', [['weekday' => 2, 'start' => '10:00', 'end' => '11:00']]);
        $rows = $this->service(KpiQuery::class)->rows($this->filter('2026-12-01', '2026-12-02'), 'show');
        self::assertSame(['Vormittag', 'Mitternacht'], array_column($rows, 'show'));
        self::assertSame([3660, 2700], array_column($rows, 'listening_seconds'));
        self::assertSame([2, 1], array_column($rows, 'sessions'), 'A begann am Vortag');
        self::assertSame([2.0, 2.0], array_column($rows, 'average_listeners'));
        self::assertSame([round(3660 / 3600, 2), round(2700 / 1800, 2)], array_column($rows, 'average_concurrent'));
        self::assertSame([1830, 1350], array_column($rows, 'average_duration_seconds'), 'Höchstens so lang wie die Sendung');
    }

    /** Termine vor Beginn der Erfassung (30.11., 23 Uhr) und Termine, die noch kommen, drücken den Schnitt nicht. */
    public function testOnlyRecordedOccurrencesCount(): void
    {
        $this->seedSessions($this->station);
        $this->createShow('Vormittag', [['weekday' => 2, 'start' => '10:00', 'end' => '11:00']]);
        $this->createShow('Wochenende', [['weekday' => 6, 'start' => '10:00', 'end' => '11:00']]);
        Clock::set(new MockClock('2026-12-02 12:00:00', 'Europe/Berlin'));
        try {
            $rows = array_column($this->service(KpiQuery::class)->rows($this->filter('2026-11-24', '2026-12-05'), 'show'), null, 'show');
        } finally {
            Clock::set(new NativeClock());
        }
        self::assertSame([1, 2.0, round(3660 / 3600, 2)], [$rows['Vormittag']['occurrences'], $rows['Vormittag']['average_listeners'], $rows['Vormittag']['average_concurrent']]);
        self::assertSame(
            [0, null, null, null, null],
            [$rows['Wochenende']['occurrences'], $rows['Wochenende']['sessions'], $rows['Wochenende']['listening_seconds'], $rows['Wochenende']['average_listeners'], $rows['Wochenende']['average_concurrent']],
        );
    }

    public function testListenersPerTrackUseOverlap(): void
    {
        $this->seedSessions($this->station);
        $this->track('2026-12-01 10:14:00', '2026-12-01 10:17:00', 'Interpret A', 'Titel eins');
        $this->track('2026-12-01 10:20:00', '2026-12-01 10:23:00', 'Interpret B', 'Titel zwei');
        $this->track('2026-12-01 12:00:00', '2026-12-01 12:03:00', 'Interpret C', 'Titel drei');

        $rows = $this->service(TrackStats::class)->rows($this->filter('2026-12-01', '2026-12-02'));
        self::assertSame(['Titel drei', 'Titel zwei', 'Titel eins'], array_column($rows, 'title'));
        // 10:14–10:17: C 180 s und D 60 s; 10:20–10:23: nur C; 12:00: E ist nicht gezählt.
        self::assertSame([0, 1, 2], array_column($rows, 'listeners'));
        self::assertSame([0, 180, 240], array_column($rows, 'listening_seconds'));
        self::assertSame([0.0, 1.0, 1.33], array_column($rows, 'average_concurrent'));

        $this->service(SettingsRegistry::class)->set('stats.track_rows_max', 10, null);
        $this->client->request('GET', '/api/stations/visador/stats/tracks.csv?from=2026-12-01&to=2026-12-01');
        $this->assertStatus(200);
        $lines = explode("\r\n", trim((string) $this->client->getResponse()->getContent()));
        self::assertSame("\u{FEFF}Beginn;Interpret;Titel;Titel wie gesendet;Hörer;Hörstunden;Gleichzeitige Hörer im Durchschnitt", $lines[0]);
        self::assertSame('01.12.2026 10:14:00;Interpret A;Titel eins;Interpret A - Titel eins;2;0,07;1,33', $lines[3]);
    }

    public function testTeamSeesScheduleButOnlyAdminChangesIt(): void
    {
        $show = $this->createShow('Frühstück', [['weekday' => 2, 'start' => '06:00', 'end' => '10:00']]);
        $team = $this->createUser('team@example.org', operator: false);
        $this->addMember($team, $this->fresh($this->station), Membership::ROLE_STATION_TEAM);
        $this->login($team);
        $this->json('GET', '/api/stations/visador/shows');
        $this->assertStatus(200);
        $this->json('PUT', '/api/stations/visador/shows/'.$show['id'], ['name' => 'Anders', 'slots' => []]);
        $this->assertStatus(403);

        $other = $this->createStation('luebeck', 'Radio Lübeck');
        $admin = $this->createUser('admin@example.org', operator: false);
        $this->addMember($admin, $other, Membership::ROLE_STATION_ADMIN);
        $this->login($admin);
        $this->json('DELETE', '/api/stations/luebeck/shows/'.$show['id']);
        $this->assertStatus(404);
    }

    public function testInvalidSlotsAreExplained(): void
    {
        $cases = [
            [['weekday' => 8, 'start' => '06:00', 'end' => '10:00'], 'Wochentag'],
            [['weekday' => 1, 'start' => '6 Uhr', 'end' => '10:00'], 'HH:MM'],
            [['weekday' => 1, 'start' => '06:00', 'end' => '06:00'], 'nicht gleich'],
        ];
        foreach ($cases as [$slot, $message]) {
            $data = $this->json('POST', '/api/stations/visador/shows', ['name' => 'Test', 'slots' => [$slot]]);
            $this->assertStatus(422);
            self::assertIsArray($data);
            self::assertStringContainsString($message, $data['error']['message']);
        }
        $this->service(SettingsRegistry::class)->set('programme.max_slots_per_show', 1, null);
        $data = $this->json('POST', '/api/stations/visador/shows', ['name' => 'Test', 'slots' => [
            ['weekday' => 1, 'start' => '06:00', 'end' => '10:00'], ['weekday' => 2, 'start' => '06:00', 'end' => '10:00'],
        ]]);
        $this->assertStatus(422);
        self::assertIsArray($data);
        self::assertStringContainsString('höchstens 1 Sendezeiten', $data['error']['message']);
    }

    /**
     * @param list<array<string, int|string>> $slots
     *
     * @return array<string, mixed>
     */
    private function createShow(string $name, array $slots): array
    {
        $data = $this->json('POST', '/api/stations/visador/shows', ['name' => $name, 'slots' => $slots]);
        $this->assertStatus(201);
        self::assertIsArray($data);

        return $data;
    }

    private function track(string $start, string $end, string $artist, string $title): void
    {
        $play = new TrackPlay($this->station, new \DateTimeImmutable($start), $artist.' - '.$title, $artist, $title, []);
        $play->end(new \DateTimeImmutable($end));
        $this->em()->persist($play);
        $this->em()->flush();
    }

    private function filter(string $from, string $to): StatsFilter
    {
        return new StatsFilter($this->stationId(), new \DateTimeImmutable($from), new \DateTimeImmutable($to));
    }

    private function stationId(): string
    {
        return $this->station->id()->toRfc4122();
    }

    private function schedule(): ShowSchedule
    {
        return $this->service(ShowSchedule::class);
    }
}
