<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Accounts\Domain\Membership;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Stats\Application\Aggregator;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * Wann, wie lange und worüber gehört wird, an von Hand gerechneten Sitzungen in der Woche vom 01.12. (Dienstag) bis
 * 07.12.2026 (Montag), Ortszeit:
 *
 * | Sitzung | Beginn               | Ende         | Sekunden | Gerät         | Weg     |
 * |---------|----------------------|--------------|----------|---------------|---------|
 * | T       | Mo 30.11. 23:30      | Di 00:30     | 3600     | unbekannt     | web     |
 * | P       | Di 01.12. 07:30      | 08:30        | 3600     | Smartphone    | web     |
 * | Q       | Mi 02.12. 07:10      | 07:20        | 600      | Smartphone    | radiode |
 * | R       | Mi 02.12. 17:00      | 19:00        | 7200     | Smart Speaker | web     |
 * | S       | Sa 05.12. 10:00      | 10:02        | 120      | Smartphone    | web     |
 * | X       | Mi 02.12. 12:00      | 13:00        | 3600     | Computer      | web     | (Bot, zählt nicht)
 *
 * In der Woche liegen von T 1800 Sekunden; zusammen 13320.
 */
final class ListeningHabitsTest extends ApiTestCase
{
    use StatsFixtures;

    private const WEEK = '/api/stations/visador/stats/habits?from=2026-12-01&to=2026-12-07';

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        Clock::set(new MockClock('2027-01-15 12:00:00', 'Europe/Berlin'));
        $this->station = $this->createStation('visador');
        $this->session($this->station, 't', '2026-11-30 23:30:00', '2026-12-01 00:30:00', 'mp3', 'web', 'Hamburg', 'VLC');
        $this->session($this->station, 'p', '2026-12-01 07:30:00', '2026-12-01 08:30:00', 'mp3', 'web', 'Hamburg', 'Chrome', device: 'Smartphone');
        $this->session($this->station, 'q', '2026-12-02 07:10:00', '2026-12-02 07:20:00', 'aac-high', 'radiode', 'Hamburg', 'Chrome', device: 'Smartphone');
        $this->session($this->station, 'r', '2026-12-02 17:00:00', '2026-12-02 19:00:00', 'mp3', 'web', 'Hamburg', 'Sonos', device: 'Smart Speaker');
        $this->session($this->station, 's', '2026-12-05 10:00:00', '2026-12-05 10:02:00', 'mp3', 'web', 'Hamburg', 'Chrome', device: 'Smartphone');
        $this->session($this->station, 'x', '2026-12-02 12:00:00', '2026-12-02 13:00:00', 'mp3', 'web', 'Hamburg', 'Chrome', counted: false, device: 'Computer');
        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($this->station->id()->toRfc4122(), new \DateTimeImmutable('2026-11-30 23:00:00'), new \DateTimeImmutable('2026-12-05 11:00:00'));
        while ($aggregator->run() > 0) {
        }
        $this->login($this->createUser());
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testHoursOfTheDay(): void
    {
        $hours = $this->habits()['hours'];
        self::assertSame(range(0, 23), array_column($hours, 'hour'));
        // Jede Uhrzeit kam in der Woche siebenmal vor: 25200 Sekunden.
        self::assertSame(['hour' => 0, 'sessions' => 0, 'listening_seconds' => 1800, 'average_concurrent' => 0.07, 'typical_duration_seconds' => null], $hours[0]);
        self::assertSame(['hour' => 7, 'sessions' => 2, 'listening_seconds' => 2400, 'average_concurrent' => 0.1, 'typical_duration_seconds' => 2100], $hours[7]);
        self::assertSame([0, 1800, 0.07, null], [$hours[8]['sessions'], $hours[8]['listening_seconds'], $hours[8]['average_concurrent'], $hours[8]['typical_duration_seconds']]);
        self::assertSame([1, 3600, 7200], [$hours[17]['sessions'], $hours[17]['listening_seconds'], $hours[17]['typical_duration_seconds']]);
        self::assertSame([0, 0], [$hours[12]['sessions'], $hours[12]['listening_seconds']], 'Der Bot zählt nicht');
    }

    public function testDurationsOfTheSessionsThatBeganInTheRange(): void
    {
        $habits = $this->habits();
        self::assertSame([4, 2100], [$habits['sessions'], $habits['typical_duration_seconds']], 'Mitte zwischen 600 und 3600 Sekunden');
        $rows = $habits['durations'];
        self::assertSame(['unter 5 Min.', '5 bis 15 Min.', '15 bis 30 Min.', '30 Min. bis 1 Std.', '1 bis 2 Std.', '2 bis 4 Std.', 'ab 4 Std.'], array_column($rows, 'duration'));
        self::assertSame([1, 1, 0, 0, 1, 1, 0], array_column($rows, 'sessions'), 'Genau eine Stunde gehört zu „1 bis 2 Std.“');
        self::assertSame([25.0, 25.0, 0.0, 0.0, 25.0, 25.0, 0.0], array_map(floatval(...), array_column($rows, 'sessions_percent')));
        self::assertSame([120, 600, 0, 0, 3600, 7200, 0], array_column($rows, 'listening_seconds'));
    }

    public function testMediaWithTypicalDurationAndHours(): void
    {
        $media = $this->habits('&by=device')['media'];
        self::assertSame(['Smart Speaker', 'Smartphone', ''], array_column($media, 'medium'), 'Meiste Hörzeit zuerst, leer heißt unbekannt');
        self::assertSame([7200, 4320, 1800], array_column($media, 'listening_seconds'));
        self::assertSame([54.1, 32.4, 13.5], array_column($media, 'share_percent'));
        self::assertSame([1, 3, 0], array_column($media, 'sessions'));
        self::assertSame([7200, 600, null], array_column($media, 'typical_duration_seconds'));
        self::assertSame([17, 7, 0], array_column($media, 'strongest_hour'));
        self::assertSame([7 => 2400, 8 => 1800, 10 => 120], array_filter($media[1]['hours']));
        self::assertCount(24, $media[1]['hours']);

        self::assertSame(['web', 'radiode'], array_column($this->habits('&by=channel')['media'], 'medium'));
        self::assertSame(['mp3', 'aac-high'], array_column($this->habits('&by=stream')['media'], 'medium'));
        self::assertSame(['Sonos', 'Chrome', 'VLC'], array_column($this->habits('&by=player')['media'], 'medium'));
    }

    public function testWorkdaysAndWeekend(): void
    {
        $weekend = $this->habits('&days=weekend');
        self::assertSame([1, 120], [$weekend['sessions'], $weekend['typical_duration_seconds']]);
        self::assertSame([1, 120, 0.02], [$weekend['hours'][10]['sessions'], $weekend['hours'][10]['listening_seconds'], $weekend['hours'][10]['average_concurrent']], '120 Sekunden an zwei Tagen');
        self::assertSame([['Smartphone', 120]], array_map(static fn (array $m): array => [$m['medium'], $m['listening_seconds']], $weekend['media']));

        $workdays = $this->habits('&days=workdays');
        self::assertSame([3, 3600], [$workdays['sessions'], $workdays['typical_duration_seconds']]);
        self::assertSame(0, $workdays['hours'][10]['listening_seconds']);
        self::assertSame([7200, 4200, 1800], array_column($workdays['media'], 'listening_seconds'));
    }

    public function testFiltersAndSettings(): void
    {
        self::assertSame(1, $this->habits('&channel=radiode')['sessions']);
        self::assertSame(3, $this->habits('&stream=mp3')['sessions']);

        $settings = $this->service(SettingsRegistry::class);
        $settings->set('stats.duration_classes', ['120', '10', '60'], null);
        $settings->set('stats.habit_rows_max', 1, null);
        $habits = $this->habits();
        self::assertSame(['unter 10 Min.', '10 Min. bis 1 Std.', '1 bis 2 Std.', 'ab 2 Std.'], array_column($habits['durations'], 'duration'));
        self::assertSame([1, 1, 1, 1], array_column($habits['durations'], 'sessions'));
        self::assertSame(['Smart Speaker', null], array_column($habits['media'], 'medium'), 'Der Rest steht zusammen');
        self::assertSame([0, 2], array_column($habits['media'], 'others'));
        self::assertSame([7200, 6120], array_column($habits['media'], 'listening_seconds'));
        self::assertSame([7200, 600], array_column($habits['media'], 'typical_duration_seconds'));
    }

    public function testHoursWithoutRecordingStayEmpty(): void
    {
        Clock::set(new MockClock('2026-12-08 06:30:00', 'Europe/Berlin'));
        $habits = $this->habits('', '/api/stations/visador/stats/habits?from=2026-12-08&to=2026-12-08');
        self::assertSame([0, 0.0], [$habits['hours'][6]['sessions'], (float) $habits['hours'][6]['average_concurrent']]);
        self::assertSame([null, null], [$habits['hours'][7]['sessions'], $habits['hours'][7]['average_concurrent']], 'Liegt noch vor uns');
        self::assertSame([0, null, []], [$habits['sessions'], $habits['typical_duration_seconds'], $habits['media']]);
    }

    public function testCsv(): void
    {
        self::assertSame([
            "\u{FEFF}Hördauer;Sitzungen;Anteil an den Sitzungen (%);Hörstunden",
            'unter 5 Min.;1;25,0;0,03',
        ], \array_slice($this->csv('durations'), 0, 2));
        self::assertSame([
            "\u{FEFF}Gerät;Sitzungen;Hörstunden;Anteil an den Hörstunden (%);Typische Hördauer (Minuten);Stärkste Stunde",
            'Smart Speaker;1;2,00;54,1;120,0;17:00',
            'Smartphone;3;1,20;32,4;10,0;07:00',
            'unbekannt;0;0,50;13,5;;00:00',
        ], $this->csv('media'));
        $hours = $this->csv('hours');
        self::assertSame("\u{FEFF}Stunde;Sitzungen;Hörstunden;Gleichzeitige Hörer im Durchschnitt;Typische Hördauer (Minuten)", $hours[0]);
        self::assertSame('07:00;2;0,67;0,10;35,0', $hours[8]);
        $grid = $this->csv('media_hours');
        self::assertCount(1 + 3 * 24, $grid);
        self::assertSame("\u{FEFF}Gerät;Stunde;Hörstunden", $grid[0]);
        self::assertSame('Smart Speaker;17:00;1,00', $grid[1 + 17]);
    }

    public function testRejectsUnknownChoicesAndForeignStations(): void
    {
        foreach (['by=wetter' => 'by', 'days=feiertag' => 'days'] as $query => $field) {
            $error = $this->json('GET', self::WEEK.'&'.$query);
            $this->assertStatus(422);
            self::assertIsArray($error);
            self::assertArrayHasKey($field, $error['error']['fields']);
            self::assertStringContainsString('Möglich sind', $error['error']['message']);
        }
        $this->client->request('GET', '/api/stations/visador/stats/habits.csv?from=2026-12-01&to=2026-12-07&table=alles');
        $this->assertStatus(422);

        $user = $this->createUser('team@example.org', operator: false);
        $this->addMember($user, $this->createStation('luebeck', 'Radio Lübeck'), Membership::ROLE_STATION_TEAM);
        $this->login($user);
        $this->json('GET', self::WEEK);
        $this->assertStatus(404);
        $this->client->request('GET', '/api/stations/visador/stats/habits.csv?table=hours');
        $this->assertStatus(404);
    }

    /** @return array<string, mixed> */
    private function habits(string $query = '', string $url = self::WEEK): array
    {
        $data = $this->json('GET', $url.$query);
        $this->assertStatus(200);
        self::assertIsArray($data);

        return $data;
    }

    /** @return list<string> */
    private function csv(string $table): array
    {
        $this->client->request('GET', '/api/stations/visador/stats/habits.csv?from=2026-12-01&to=2026-12-07&by=device&table='.$table);
        $this->assertStatus(200);

        return explode("\r\n", trim((string) $this->client->getResponse()->getContent()));
    }
}
