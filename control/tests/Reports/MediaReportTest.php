<?php

declare(strict_types=1);

namespace App\Tests\Reports;

use App\Accounts\Domain\Membership;
use App\Reports\Application\MediaReport;
use App\Reports\Application\SvgChart;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;

final class MediaReportTest extends ApiTestCase
{
    use ReportFixtures;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
        $this->closedNovember($this->station);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testEveryFigureNamesItsDefinition(): void
    {
        $this->login($this->createUser());
        $report = $this->json('GET', '/api/stations/visador/reports/2026-11');
        $this->assertStatus(200);
        self::assertIsArray($report);
        self::assertSame('November 2026', $report['period_label']);
        self::assertNotEmpty($report['figures']);
        foreach ($report['figures'] as $figure) {
            self::assertGreaterThan(30, mb_strlen($figure['definition']), $figure['label'].' braucht eine Definition');
        }
        foreach ($report['sections'] as $section) {
            self::assertGreaterThan(20, mb_strlen($section['definition']), $section['title'].' braucht eine Definition');
        }
        self::assertStringContainsString('ab 60 Sekunden', $report['definition']);
        self::assertStringContainsString('Bots nach', $report['definition']);
        $sessions = array_column($report['figures'], null, 'key')['sessions'];
        // November: A (30.11., 600 s im Monat), g und h.
        self::assertSame('3', $sessions['value']);
        self::assertStringContainsString('DB-IP', $report['attribution']);
    }

    public function testVideoSectionStandsOnlyInMonthsWithPicture(): void
    {
        $this->login($this->createUser());
        $report = $this->json('GET', '/api/stations/visador/reports/2026-11');
        self::assertArrayNotHasKey('video', array_column($report['sections'], null, 'key'), 'Ohne Bild im Monat nennen die Mediadaten kein Video.');
        $figures = array_column($report['figures'], 'value', 'key');

        // Der Monat bekommt Zuschauer: 14 Sitzungen von 9 Zuschauern, 5,5 Stunden, im Schnitt 27:30, höchstens 4 zugleich.
        $video = ['totals' => ['sessions' => 14, 'viewers' => 9, 'watch_seconds' => 19800, 'average_duration_seconds' => 1650, 'peak_concurrent' => 4],
            'qualities' => [['quality' => '720p', 'segments' => 3100, 'share_percent' => 77.5], ['quality' => '480p', 'segments' => 900, 'share_percent' => 22.5]]];
        $this->service(\Doctrine\DBAL\Connection::class)->executeStatement("UPDATE stats_report_versions SET figures = figures || jsonb_build_object('video', ?::jsonb)", [json_encode($video, \JSON_THROW_ON_ERROR)]);
        $this->service(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $report = $this->json('GET', '/api/stations/visador/reports/2026-11');
        $section = array_column($report['sections'], null, 'key')['video'];
        self::assertSame('Video', $section['title']);
        self::assertSame(['Zuschauer von Video', 'Wert'], $section['columns']);
        self::assertSame([
            ['Zuschauer', '9'],
            ['Sitzungen', '14'],
            ['Sehstunden', '5,5'],
            ['Durchschnittliche Sehdauer', '27 Min. 30 Sek.'],
            ['Gleichzeitige Zuschauer in der Spitze', '4'],
            ['Anteil der Qualität 720p', '77,5 %'],
            ['Anteil der Qualität 480p', '22,5 %'],
        ], $section['rows']);
        self::assertNull($section['chart']);
        self::assertStringContainsString('gehen in keine Zahl des Hörfunks ein', $section['definition']);
        self::assertStringContainsString('ab 60 Sekunden', $section['definition']);
        self::assertSame($figures, array_column($report['figures'], 'value', 'key'), 'Die Kennzahlen des Hörfunks bleiben, wie sie waren.');

        // Gesendet, aber niemand sah zu: Der Abschnitt sagt das, statt zu fehlen.
        $video['totals'] = ['sessions' => 0, 'viewers' => 0, 'watch_seconds' => 0, 'average_duration_seconds' => 0, 'peak_concurrent' => 0];
        $video['qualities'] = [];
        $this->service(\Doctrine\DBAL\Connection::class)->executeStatement("UPDATE stats_report_versions SET figures = figures || jsonb_build_object('video', ?::jsonb)", [json_encode($video, \JSON_THROW_ON_ERROR)]);
        $this->service(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $report = $this->json('GET', '/api/stations/visador/reports/2026-11');
        self::assertSame([['Zuschauer', '0'], ['Sitzungen', '0'], ['Sehstunden', '0,0'], ['Durchschnittliche Sehdauer', '0 Min. 00 Sek.'], ['Gleichzeitige Zuschauer in der Spitze', '0']], array_column($report['sections'], null, 'key')['video']['rows']);

        // Das PDF trägt den Abschnitt mit.
        $this->client->request('GET', '/api/stations/visador/reports/2026-11/report.pdf');
        $this->assertStatus(200);
    }

    /** Die Testdaten beginnen am 12.11. um 8 Uhr: Davor bleibt der Bericht leer, statt null Hörer zu behaupten (Issue 206). */
    public function testDaysBeforeTheRecordingStayEmpty(): void
    {
        $this->login($this->createUser());
        $report = $this->json('GET', '/api/stations/visador/reports/2026-11');
        self::assertIsArray($report);
        $figures = array_column($report['figures'], null, 'key');
        self::assertStringContainsString('Die Erfassung begann am 12.11.2026', $figures['average_concurrent']['definition']);
        self::assertSame('48 Min. 20 Sek.', $figures['average_duration_seconds']['value'], '8700 Sekunden in drei Sitzungen');
        self::assertStringContainsString('die im Monat liefen', $figures['average_duration_seconds']['definition']);
        $sections = array_column($report['sections'], null, 'key');
        self::assertSame(['11.11.', '–', '–', '–'], $sections['day']['rows'][10]);
        self::assertSame(['12.11.', '1,5', '0,09', '1'], $sections['day']['rows'][11]);
        self::assertSame(['13.11.', '0,0', '0,00', '0'], $sections['day']['rows'][12]);
        self::assertStringContainsString('Die Erfassung begann am 12.11.2026', $sections['day']['definition']);
        self::assertStringContainsString('Internetanschluss und Player', array_column($report['rules'], 'value', 'label')['Einzelne Hörer']);
    }

    public function testChartsLeaveGapsWhereNothingWasRecorded(): void
    {
        $svg = SvgChart::line([null, null, 2.0, 4.0, null, 1.0], ['a', 'b', 'c', 'd', 'e', 'f'], '#111111', 'Titel', 'Text');
        self::assertSame(1, substr_count($svg, '<polyline'), 'Zwei Werte nebeneinander ergeben eine Linie');
        self::assertSame(1, substr_count($svg, '<circle'), 'Ein einzelner Wert ergibt einen Punkt');
        $grid = SvgChart::grid([1 => [0 => 1.0, 1 => 0.0]], '#d61f7a', 'Titel', 'Text');
        self::assertSame(2, substr_count($grid, 'fill="#d61f7a"'), 'Nur erfasste Stunden sind gefüllt');
        self::assertSame(7 * 24 - 2, substr_count($grid, 'fill="none"'));
    }

    public function testTopRowsFollowSettings(): void
    {
        $this->service(SettingsRegistry::class)->set('reports.top_rows', 3, null);
        $this->service(SettingsRegistry::class)->set('stats.excluded_networks', ['192.0.2.0/24'], null);
        $this->login($this->createUser());
        $report = $this->json('GET', '/api/stations/visador/reports/2026-11');
        self::assertIsArray($report);
        $players = array_column($report['sections'], null, 'key')['player'];
        // Sortiert nach Hörstunden: g (Chrome) 90 Minuten vor h (VLC) 45 Minuten.
        self::assertSame(['Chrome', 'VLC'], \array_slice(array_column($players['rows'], 0), 0, 2));
        self::assertLessThanOrEqual(4, \count($players['rows']), 'Drei Einträge und höchstens eine Zeile „Weitere“');
        self::assertStringNotContainsString('192.0.2', json_encode($report, \JSON_THROW_ON_ERROR), 'Prüfnetze stehen nur als Anzahl im Bericht');
    }

    public function testTextOnBrandColorHasContrast(): void
    {
        self::assertSame('#ffffff', MediaReport::textOn('#d61f7a'));
        self::assertSame('#111111', MediaReport::textOn('#fed329'));
        self::assertSame('#111111', MediaReport::textOn('#0a86ad'));
        self::assertSame('#ffffff', MediaReport::textOn('#111111'));
    }

    public function testPdfHasLogoAndEveryPage(): void
    {
        $this->login($this->createUser());
        $this->uploadLogo('visador', self::png());
        $this->assertStatus(200);
        $this->json('PUT', '/api/stations/visador/branding', ['brand_color' => '#D61F7A']);
        $this->assertStatus(200);

        $this->client->request('GET', '/api/stations/visador/reports/2026-11/report.pdf');
        $this->assertStatus(200);
        $response = $this->client->getResponse();
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        $pdf = (string) $response->getContent();
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertGreaterThanOrEqual(2, preg_match_all('~/Type\s*/Page[^s]~', $pdf));
        self::assertStringContainsString('/Subtype /Image', $pdf, 'Das Logo steht im PDF');

        // Zum Ansehen jeder Seite: pdftoppm -png -r 60 var/test-reports/media.pdf var/test-reports/media
        $dir = static::getContainer()->getParameter('kernel.project_dir').'/var/test-reports';
        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }
        file_put_contents($dir.'/media.pdf', $pdf);
    }

    public function testLogoIsChecked(): void
    {
        $this->login($this->createUser());
        $this->uploadLogo('visador', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'logo.svg');
        $this->assertStatus(422);
        $this->uploadLogo('visador', '<svg xmlns="http://www.w3.org/2000/svg" onload="x()"><rect width="1" height="1"/></svg>', 'logo.svg');
        $this->assertStatus(422);
        $this->uploadLogo('visador', "\xFF\xD8\xFF\xE0 jpg", 'logo.jpg');
        $this->assertStatus(422);
        self::assertStringContainsString('PNG- oder SVG', (string) $this->client->getResponse()->getContent());

        $this->service(SettingsRegistry::class)->set('reports.logo_max_bytes', 10240, null);
        $this->uploadLogo('visador', self::png(120, 120, true));
        $this->assertStatus(422);
        self::assertStringContainsString('reports.logo_max_bytes', (string) $this->client->getResponse()->getContent());

        $this->uploadLogo('visador', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="#d61f7a"/></svg>', 'logo.svg');
        $this->assertStatus(200);
        $this->client->request('GET', '/api/stations/visador/logo');
        $this->assertStatus(200);
        self::assertSame('image/svg+xml', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('sandbox', (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));

        $team = $this->createUser('team@example.org', operator: false);
        // Nach den Anfragen ist der EntityManager geleert; der Sender wird neu geladen.
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        $this->addMember($team, $station, Membership::ROLE_STATION_TEAM);
        $this->login($team);
        $this->uploadLogo('visador', self::png());
        $this->assertStatus(403);
    }

    public function testAdvertiserSeesOnlyGrantedStations(): void
    {
        $this->createStation('luebeck', 'Radio Lübeck');
        $advertiser = $this->createUser('werbung@example.org', operator: false);
        $this->addMember($advertiser, $this->station, Membership::ROLE_ADVERTISER);
        $this->login($advertiser);

        $this->json('GET', '/api/stations/visador/reports/2026-11');
        $this->assertStatus(200);
        $this->client->request('GET', '/api/stations/visador/reports/2026-11/report.pdf');
        $this->assertStatus(200);
        $stations = $this->json('GET', '/api/reports/stations');
        self::assertIsArray($stations);
        self::assertSame(['visador'], array_column($stations['stations'], 'slug'));
        self::assertSame([['period' => '2026-11', 'version' => 1]], $stations['stations'][0]['periods']);

        $this->json('GET', '/api/stations/luebeck/reports/2026-11');
        $this->assertStatus(404);
        // Werbekunden sehen keine Live-Statistik, keinen Sender und keine Freigaben.
        foreach (['/api/stations/visador/stats', '/api/stations/visador', '/api/stations/visador/shares', '/api/stations/visador/stats/versions'] as $path) {
            $this->json('GET', $path);
            $this->assertStatus(404);
        }
        $list = $this->json('GET', '/api/stations');
        self::assertIsArray($list);
        self::assertSame([], array_column($list['stations'] ?? [], 'slug'));
    }

    public function testGuessedIdOfOtherStationIs404(): void
    {
        $this->login($this->createUser());
        $share = $this->json('POST', '/api/stations/visador/reports/2026-11/shares', ['days' => 7]);
        $this->assertStatus(201);
        self::assertIsArray($share);

        $other = $this->createStation('luebeck', 'Radio Lübeck');
        $admin = $this->createUser('admin@example.org', operator: false);
        $this->addMember($admin, $other, Membership::ROLE_STATION_ADMIN);
        $this->login($admin);
        $this->json('DELETE', '/api/stations/luebeck/shares/'.$share['id']);
        $this->assertStatus(404);
        $this->json('GET', '/api/stations/visador/reports/2026-11');
        $this->assertStatus(404);
        $this->json('GET', '/api/stations/luebeck/reports/2026-11');
        $this->assertStatus(404, 'Für Lübeck gibt es keine Fassung');
    }
}
