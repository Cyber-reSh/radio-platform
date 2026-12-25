<?php

declare(strict_types=1);

namespace App\Tests\UsageReports;

use App\Accounts\Domain\Membership;
use App\Encoder\Domain\SourceEvent;
use App\Encoder\Domain\TrackPlay;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Stats\Application\Aggregator;
use App\Tests\Stats\StatsFixtures;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * Sendemeldung für GEMA und GVL (Issue 177): jede Ausstrahlung genau einmal, fehlende Angaben und Lücken mit Grund.
 * Zeiten in Ortszeit, im Dezember UTC+1.
 */
final class UsageReportTest extends ApiTestCase
{
    use StatsFixtures;

    private const DAY = 'from=2026-12-01&to=2026-12-01';
    private const COMPLETE = ['isrc' => 'DE-A12-26-00001', 'publisher' => 'Küstenklang', 'labelcode' => 'lc 1234', 'album' => 'Hafenlichter'];

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        Clock::set(new MockClock('2026-12-10 12:00:00', 'Europe/Berlin'));
        $this->station = $this->createStation('visador');
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    /** @param array<string, string> $extra */
    private function play(string $start, ?string $end, ?string $artist, string $title, array $extra = [], string $day = '2026-12-01'): void
    {
        $play = new TrackPlay($this->stationReference(), new \DateTimeImmutable($day.' '.$start), $artist === null ? $title : $artist.' - '.$title, $artist, $title, $extra);
        if ($end !== null) {
            $play->end(new \DateTimeImmutable($end < $start ? $day.' '.$end.' +1 day' : $day.' '.$end));
        }
        $this->em()->persist($play);
        $this->em()->flush();
    }

    /** Nach einer Anfrage kennt der EntityManager den Sender aus setUp() nicht mehr. */
    private function stationReference(): Station
    {
        return $this->em()->getReference(Station::class, $this->station->id()) ?? throw new \LogicException('Der Sender fehlt.');
    }

    private function event(string $type, string $at): void
    {
        $this->em()->persist(new SourceEvent($this->stationReference(), $type, new \DateTimeImmutable($at), []));
        $this->em()->flush();
    }

    private function set(string $key, mixed $value): void
    {
        $this->service(SettingsRegistry::class)->set($key, $value, null);
    }

    /** @return list<array<string, string>> Zeilen der Datei, je Spaltenüberschrift */
    private function csv(string $file, string $query = self::DAY): array
    {
        $this->client->request('GET', '/api/stations/visador/usage-report/'.$file.'.csv?'.$query);
        $this->assertStatus(200);
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith("\u{FEFF}", $content);
        $lines = explode("\r\n", rtrim(substr($content, 3), "\r\n"));
        $head = str_getcsv(array_shift($lines), ';', '"', '');
        $rows = [];
        foreach ($lines as $line) {
            $rows[] = array_combine(array_map(strval(...), $head), array_map(strval(...), str_getcsv($line, ';', '"', '')));
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function report(string $query = self::DAY): array
    {
        $data = $this->json('GET', '/api/stations/visador/usage-report?'.$query);
        $this->assertStatus(200);
        self::assertIsArray($data);

        return $data;
    }

    /** @return array<string, mixed> */
    private function titles(string $query = self::DAY): array
    {
        $data = $this->json('GET', '/api/stations/visador/usage-report/titles?'.$query);
        $this->assertStatus(200);
        self::assertIsArray($data);

        return $data;
    }

    public function testEveryBroadcastAppearsOnceWithItsDuration(): void
    {
        $this->play('23:58:00', '00:02:00', 'Möwenchor', 'Über Mitternacht', [], '2026-11-30');
        $this->play('10:00:00', '10:03:30', 'Möwenchor', 'Hafenlicht', self::COMPLETE);
        $this->play('10:03:30', '10:07:00', 'Nordwind', 'Deichgraf');
        $this->play('11:00:00', '11:03:31', 'Möwenchor', 'Hafenlicht', self::COMPLETE);
        $this->play('23:59:00', '00:03:00', 'Nordwind', 'Letzter Zug');
        $this->play('00:03:00', '00:05:00', 'Nordwind', 'Morgen', [], '2026-12-02');
        $this->login($this->createUser());

        $rows = $this->csv('broadcasts');
        self::assertSame(['Hafenlicht', 'Deichgraf', 'Hafenlicht', 'Letzter Zug'], array_column($rows, 'Titel'), 'Eine Ausstrahlung gehört zu dem Tag, an dem sie beginnt.');
        self::assertSame([
            'Datum' => '01.12.2026',
            'Uhrzeit' => '10:00:00',
            'Dauer' => '00:03:30',
            'Dauer in Sekunden' => '210',
            'Interpret' => 'Möwenchor',
            'Titel' => 'Hafenlicht',
            'Album' => 'Hafenlichter',
            'Label' => 'Küstenklang',
            'Labelcode' => 'LC 01234',
            'ISRC' => 'DEA122600001',
            'Katalognummer oder EAN' => '',
            'Titel wie gesendet' => 'Möwenchor - Hafenlicht',
            'Fehlende Angaben' => '',
        ], $rows[0]);
        self::assertSame('Label, Labelcode, ISRC oder Katalognummer', $rows[1]['Fehlende Angaben']);
        self::assertSame('00:04:00', $rows[3]['Dauer'], 'Die Dauer zählt über Mitternacht weiter.');
        self::assertStringContainsString('sendemeldung-visador-2026-12-01-2026-12-01-ausstrahlungen.csv', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    public function testShortInterruptionStaysOneBroadcast(): void
    {
        $this->play('12:00:00', '12:02:00', 'Nordwind', 'Deichgraf');
        $this->play('12:02:20', '12:04:00', 'Nordwind', 'Deichgraf');
        $this->login($this->createUser());

        $rows = $this->csv('broadcasts');
        self::assertCount(1, $rows);
        self::assertSame(['12:00:00', '220'], [$rows[0]['Uhrzeit'], $rows[0]['Dauer in Sekunden']], 'Die Unterbrechung selbst zählt nicht als Spieldauer.');

        $this->set('usage_reports.merge_seconds', 10);
        self::assertCount(2, $this->csv('broadcasts'));
    }

    public function testTitlesCountTheirBroadcasts(): void
    {
        $this->play('10:00:00', '10:03:30', 'Möwenchor', 'Hafenlicht');
        $this->play('10:03:30', '10:07:00', 'Nordwind', 'Deichgraf');
        $this->play('11:00:00', '11:03:31', 'MÖWENCHOR', 'Hafenlicht', self::COMPLETE);
        $this->login($this->createUser());

        $rows = $this->csv('titles');
        self::assertSame(['Hafenlicht', 'Deichgraf'], array_column($rows, 'Titel'), 'Groß- und Kleinschreibung trennt keine Titel.');
        self::assertSame(['2', '00:07:01', '421'], [$rows[0]['Ausstrahlungen'], $rows[0]['Spieldauer'], $rows[0]['Spieldauer in Sekunden']]);
        self::assertSame(['01.12.2026 10:00:00', '01.12.2026 11:00:00'], [$rows[0]['Erste Ausstrahlung'], $rows[0]['Letzte Ausstrahlung']]);
        self::assertSame('DEA122600001', $rows[0]['ISRC'], 'Angaben, die nur eine Ausstrahlung mitbringt, gelten für den Titel.');
        self::assertSame('', $rows[0]['Fehlende Angaben']);
        self::assertSame(['DEA122600001', '', 'DEA122600001'], array_column($this->csv('broadcasts'), 'ISRC'));
    }

    public function testRunningTitleHasNoDurationYet(): void
    {
        Clock::set(new MockClock('2026-12-01 10:02:00', 'Europe/Berlin'));
        $this->play('10:00:00', null, 'Möwenchor', 'Hafenlicht', self::COMPLETE);
        $this->login($this->createUser());

        $rows = $this->csv('broadcasts');
        self::assertSame(['', ''], [$rows[0]['Dauer'], $rows[0]['Dauer in Sekunden']]);
        self::assertSame('Spieldauer (läuft noch)', $rows[0]['Fehlende Angaben']);
    }

    public function testMissingDetailsCanBeAdded(): void
    {
        $this->play('10:00:00', '10:03:30', 'Nordwind', 'Deichgraf');
        $this->play('10:03:30', '10:06:00', null, 'Hafenrundfahrt', ['isrc' => 'kaputt']);
        $this->login($this->createUser());

        $open = $this->titles();
        self::assertSame(2, $open['total']);
        self::assertSame(['artist', 'label', 'label_code', 'recording_id'], $open['rows'][0]['missing'], 'Ein ungültiger ISRC aus der Quelle zählt als fehlend.');
        self::assertSame(['label', 'label_code', 'recording_id'], $open['rows'][1]['missing']);

        $this->json('PUT', '/api/stations/visador/track-details', [
            'raw_title' => 'Hafenrundfahrt', 'artist' => 'Die Lotsen', 'label' => 'Küstenklang', 'label_code' => '12345', 'isrc' => 'de-a12-26-00002',
        ]);
        $this->assertStatus(200);
        self::assertSame(['Deichgraf'], array_column($this->titles()['rows'], 'title'));
        $row = $this->csv('broadcasts')[1];
        self::assertSame(['Die Lotsen', 'Hafenrundfahrt', 'LC 12345', 'DEA122600002', ''], [$row['Interpret'], $row['Titel'], $row['Labelcode'], $row['ISRC'], $row['Fehlende Angaben']]);

        $all = $this->titles(self::DAY.'&show=all&search=lotsen');
        self::assertSame(['Hafenrundfahrt'], array_column($all['rows'], 'raw_title'), 'Die Suche findet auch nachgetragene Angaben.');

        // Leere Felder nehmen den Nachtrag zurück.
        $this->json('PUT', '/api/stations/visador/track-details', ['raw_title' => 'Hafenrundfahrt']);
        $this->assertStatus(200);
        self::assertSame(2, $this->titles()['total']);
        self::assertSame(0, (int) $this->statsDb()->fetchOne('SELECT count(*) FROM track_details'));
    }

    public function testDetailsAreValidatedWithClearMessages(): void
    {
        $this->play('10:00:00', '10:03:30', 'Nordwind', 'Deichgraf');
        $this->login($this->createUser());
        foreach ([
            'isrc' => ['DE-A12', 'ISRC'],
            'label_code' => ['Küste', 'Labelcode'],
        ] as $field => [$value, $word]) {
            $data = $this->json('PUT', '/api/stations/visador/track-details', ['raw_title' => 'Nordwind - Deichgraf', $field => $value]);
            $this->assertStatus(422);
            self::assertIsArray($data);
            self::assertStringContainsString($word, $data['error']['message']);
            self::assertArrayHasKey($field, $data['error']['fields']);
        }
        $data = $this->json('PUT', '/api/stations/visador/track-details', ['raw_title' => 'Gibt es nicht', 'label' => 'Küstenklang']);
        $this->assertStatus(404);
        self::assertIsArray($data);
        self::assertStringContainsString('Gibt es nicht', $data['error']['message']);
    }

    public function testSpokenEntriesLeaveTheReport(): void
    {
        $this->play('10:00:00', '10:05:00', null, 'Nachrichten');
        $this->play('10:05:00', '10:08:00', 'Nordwind', 'Deichgraf');
        $this->login($this->createUser());
        $this->json('PUT', '/api/stations/visador/track-details', ['raw_title' => 'Nachrichten', 'is_music' => false]);
        $this->assertStatus(200);

        self::assertSame(['Deichgraf'], array_column($this->csv('broadcasts'), 'Titel'));
        self::assertSame(['Deichgraf'], array_column($this->csv('titles'), 'Titel'));
        self::assertSame(['Deichgraf'], array_column($this->titles()['rows'], 'title'));
        self::assertSame(['Nachrichten'], array_column($this->titles(self::DAY.'&show=spoken')['rows'], 'raw_title'));
        $report = $this->report();
        self::assertSame([1, 1, 1, 180], [$report['broadcasts'], $report['titles'], $report['spoken'], $report['music_seconds']]);
    }

    public function testGapsNameTheirReason(): void
    {
        $this->event(SourceEvent::CONNECTED, '2026-11-30 08:00:00');
        $this->play('00:00:00', '08:00:00', 'Nordwind', 'Lange Nacht');
        $this->play('08:03:00', '08:06:00', 'Nordwind', 'Deichgraf');
        $this->play('08:30:00', '09:00:00', 'Möwenchor', 'Hafenlicht');
        $this->event(SourceEvent::DISCONNECTED, '2026-12-01 09:00:00');
        $this->event(SourceEvent::CONNECTED, '2026-12-01 10:00:00');
        $this->play('10:20:00', '10:25:00', 'Möwenchor', 'Hafenlicht');
        $this->event(SourceEvent::SILENCE_STARTED, '2026-12-01 10:25:00');
        $this->login($this->createUser());

        $rows = $this->csv('gaps');
        self::assertSame([
            ['01.12.2026 00:00:00', '01.12.2026 08:00:00', 'Titel läuft auffällig lang', 'Nordwind - Lange Nacht'],
            ['01.12.2026 08:06:00', '01.12.2026 08:30:00', 'Auf Sendung ohne Titelangabe', ''],
            ['01.12.2026 08:30:00', '01.12.2026 09:00:00', 'Titel läuft auffällig lang', 'Möwenchor - Hafenlicht'],
            ['01.12.2026 09:00:00', '01.12.2026 10:20:00', 'Keine Zuspielung oder nur Stille, Auf Sendung ohne Titelangabe', ''],
            ['01.12.2026 10:25:00', '02.12.2026 00:00:00', 'Keine Zuspielung oder nur Stille', ''],
        ], array_map(static fn (array $row): array => [$row['Beginn'], $row['Ende'], $row['Grund'], $row['Titel']], $rows));
        self::assertSame('00:24:00', $rows[1]['Dauer']);

        $report = $this->report();
        self::assertSame(5, $report['gaps']['total']);
        self::assertSame(['no_source', 'no_title'], $report['gaps']['rows'][3]['reasons']);
        self::assertSame(9 * 3600 + 25 * 60, $report['airtime_seconds'], '0 bis 9 Uhr und 10:00 bis 10:25 Uhr');
        self::assertTrue($report['airtime_complete']);

        $this->set('usage_reports.gap_minutes', 30);
        $this->set('usage_reports.long_title_minutes', 600);
        self::assertSame(['09:00:00', '10:25:00'], array_map(static fn (array $row): string => substr($row['Beginn'], 11), $this->csv('gaps')));
    }

    public function testReserveSourceCountsAsAirtime(): void
    {
        $this->event(SourceEvent::CONNECTED, '2026-12-01 08:00:00');
        $this->event(SourceEvent::RESERVE_CONNECTED, '2026-12-01 08:30:00');
        $this->event(SourceEvent::DISCONNECTED, '2026-12-01 09:00:00');
        $this->event(SourceEvent::RESERVE_DISCONNECTED, '2026-12-01 10:00:00');
        $this->login($this->createUser());

        self::assertSame(7200, $this->report()['airtime_seconds']);
    }

    public function testAirtimeBeforeTheRetentionIsUnknown(): void
    {
        $this->set('retention.source_state_days', 30);
        // Die Meldung „verbunden“ ist gelöscht; geblieben ist nur das spätere Trennen.
        $this->event(SourceEvent::DISCONNECTED, '2026-11-15 12:00:00');
        $this->login($this->createUser());

        $report = $this->report('from=2026-11-01&to=2026-11-30');
        self::assertFalse($report['airtime_complete']);
        self::assertSame(5 * 86400, $report['airtime_seconds'], 'Vom 10.11. um 12 Uhr (30 Tage vor jetzt) bis zum Trennen; davor ist der Stand unbekannt.');
        self::assertSame(['unknown', 'no_title', 'no_source'], $report['gaps']['rows'][0]['reasons']);
    }

    public function testFiguresForTheLicence(): void
    {
        $this->event(SourceEvent::CONNECTED, '2026-12-01 08:00:00');
        $this->event(SourceEvent::DISCONNECTED, '2026-12-01 12:00:00');
        $this->play('10:00:00', '11:00:00', 'Nordwind', 'Konzert');
        $this->play('11:00:00', '11:05:00', 'Nordwind', 'Deichgraf');
        $this->session($this->station, 'a', '2026-12-01 10:00:00', '2026-12-01 11:30:00', 'mp3', 'web', 'Mecklenburg-Vorpommern', 'VLC');
        $this->session($this->station, 'b', '2026-12-01 10:00:00', '2026-12-01 10:30:00', 'mp3', 'web', 'Mecklenburg-Vorpommern', 'VLC');
        $this->session($this->station, 'c', '2026-12-01 10:00:00', '2026-12-01 10:30:00', 'mp3', 'web', 'Wien', 'VLC');
        $this->statsDb()->executeStatement("UPDATE stats_sessions SET country = 'AT' WHERE region = 'Wien'");
        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($this->station->id()->toRfc4122(), new \DateTimeImmutable('2026-12-01 08:00:00'), new \DateTimeImmutable('2026-12-01 12:00:00'));
        while ($aggregator->run() > 0) {
        }
        $this->login($this->createUser());

        $report = $this->report();
        self::assertSame(4 * 3600, $report['airtime_seconds']);
        self::assertSame(27.1, $report['music_percent'], '65 von 240 Minuten');
        self::assertSame(0.5, $report['average_home_listeners'], '2 Hörstunden in Deutschland auf 4 Sendestunden');
        self::assertSame(20.0, (float) $report['foreign_percent'], '0,5 von 2,5 Hörstunden');
        self::assertSame(3, $report['listeners_per_day']);

        $this->set('usage_reports.home_country', 'AT');
        self::assertSame(80.0, (float) $this->report()['foreign_percent']);
    }

    public function testRulesComeFromTheSettings(): void
    {
        $this->play('10:00:00', '10:03:30', 'Nordwind', 'Deichgraf', ['x-label' => 'Küstenklang', 'EAN' => '4006381333931']);
        $this->login($this->createUser());
        self::assertSame(['label', 'label_code'], $this->titles()['rows'][0]['missing'], 'Eine EAN genügt an Stelle des ISRC.');

        $this->set('usage_reports.source_fields', ['label=x-label']);
        self::assertSame(['label_code', 'recording_id'], $this->titles()['rows'][0]['missing']);
        $this->set('usage_reports.required_fields', ['artist', 'title', 'label']);
        self::assertSame(0, $this->titles()['total']);

        $this->play('11:00:00', '11:03:30', null, 'Ohne Interpret');
        $this->play('11:03:30', '11:07:00', null, 'Auch ohne');
        $this->set('usage_reports.rows_max', 10);
        self::assertCount(2, $this->titles()['rows']);

        $this->set('usage_reports.max_days', 31);
        $data = $this->json('GET', '/api/stations/visador/usage-report?from=2026-10-01&to=2026-11-30');
        $this->assertStatus(422);
        self::assertIsArray($data);
        self::assertStringContainsString('61 Tage', $data['error']['message']);
        self::assertStringContainsString('usage_reports.max_days', $data['error']['message']);
    }

    public function testFormulasStayText(): void
    {
        $this->play('10:00:00', '10:03:30', '=HYPERLINK("https://example.org")', '+49; "Titel"');
        $this->login($this->createUser());
        $row = $this->csv('broadcasts')[0];
        self::assertSame(['\'=HYPERLINK("https://example.org")', '\'+49; "Titel"'], [$row['Interpret'], $row['Titel']]);
    }

    public function testRightsFollowTheStation(): void
    {
        $this->play('10:00:00', '10:03:30', 'Nordwind', 'Deichgraf');
        $team = $this->createUser('team@example.org', operator: false);
        $this->addMember($team, $this->station, Membership::ROLE_STATION_TEAM);
        $stranger = $this->createUser('fremd@example.org', operator: false);
        $this->addMember($stranger, $this->createStation('luebeck', 'Radio Lübeck'), Membership::ROLE_STATION_ADMIN);
        $this->client->request('GET', '/api/stations/visador/usage-report/broadcasts.csv?'.self::DAY);
        $this->assertStatus(401);

        $this->login($team);
        self::assertCount(1, $this->csv('broadcasts'));
        $this->json('PUT', '/api/stations/visador/track-details', ['raw_title' => 'Nordwind - Deichgraf', 'label' => 'Küstenklang']);
        $this->assertStatus(403);

        $this->login($stranger);
        foreach (['', '/titles', '/broadcasts.csv', '/titles.csv', '/gaps.csv'] as $path) {
            $this->json('GET', '/api/stations/visador/usage-report'.$path.'?'.self::DAY);
            $this->assertStatus(404, $path);
        }
        $this->json('PUT', '/api/stations/visador/track-details', ['raw_title' => 'Nordwind - Deichgraf', 'label' => 'Küstenklang']);
        $this->assertStatus(404);
    }
}
