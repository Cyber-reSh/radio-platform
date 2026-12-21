<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Accounts\Domain\Membership;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;

final class StatsControllerTest extends ApiTestCase
{
    use StatsFixtures;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
        $this->seedSessions($this->station);
    }

    public function testTeamSeesOwnStationOnly(): void
    {
        $this->createStation('luebeck', 'Radio Lübeck');
        $user = $this->createUser('team@example.org', operator: false);
        $this->addMember($user, $this->station, Membership::ROLE_STATION_TEAM);
        $this->login($user);

        $data = $this->json('GET', '/api/stations/visador/stats?from=2026-12-01&to=2026-12-01&group=channel');
        $this->assertStatus(200);
        self::assertIsArray($data);
        self::assertSame(3, $data['totals']['sessions']);
        self::assertNull($data['previous'], 'Der 30.11. ist nur ab 23:50 Uhr erfasst: kein Vergleich (Issue 80).');
        self::assertNull($data['previous_year']);
        self::assertSame('2026-11-30', $data['recorded_since']);
        self::assertSame(60, $data['definitions']['min_session_duration_seconds']);
        self::assertSame(['web', 'radiode'], array_column($data['rows'], 'channel'));

        $this->json('GET', '/api/stations/luebeck/stats?from=2026-12-01&to=2026-12-01');
        $this->assertStatus(404);
        $this->client->request('GET', '/api/stations/luebeck/stats.csv?from=2026-12-01&to=2026-12-01');
        $this->assertStatus(404);
    }

    public function testCsvUsesSemicolonAndGermanDecimal(): void
    {
        $this->login($this->createUser());
        $this->client->request('GET', '/api/stations/visador/stats.csv?from=2026-12-01&to=2026-12-01&group=region');
        $this->assertStatus(200);
        $response = $this->client->getResponse();
        self::assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('statistik-visador-2026-12-01-2026-12-01-region.csv', (string) $response->headers->get('Content-Disposition'));
        $lines = explode("\r\n", trim((string) $response->getContent()));
        self::assertSame("\u{FEFF}Land;Region;Sitzungen;Hörstunden;Durchschnittliche Hördauer (Minuten);Anteil an den Hörstunden (%)", $lines[0]);
        // 6660 s = 1,85 h; 6660 / 2 = 3330 s = 55,5 min.
        self::assertSame('DE;Mecklenburg-Vorpommern;2;1,85;55,5;78,7', $lines[1]);
        self::assertSame('DE;Schleswig-Holstein;1;0,50;30,0;21,3', $lines[2]);
    }

    public function testCsvOfWeekdayGridNamesDays(): void
    {
        $this->login($this->createUser());
        $this->client->request('GET', '/api/stations/visador/stats.csv?from=2026-12-01&to=2026-12-01&group=weekday');
        $lines = explode("\r\n", trim((string) $this->client->getResponse()->getContent()));
        self::assertCount(1 + 7 * 24, $lines);
        self::assertSame('Dienstag;00:00;1;0,83;0,83;2', $lines[1 + 24]);
    }

    public function testInvalidInputIsExplained(): void
    {
        $this->login($this->createUser());
        $cases = [
            '?from=2026-13-01' => 'kein gültiges Datum',
            '?from=2026-12-05&to=2026-12-01' => 'vor seinem Beginn',
            '?group=week' => 'Gruppierung „week“ gibt es nicht',
            '?stream=ogg' => 'Stream „ogg“',
            '?channel=Radio%20DE' => 'unerlaubte Zeichen',
        ];
        foreach ($cases as $query => $message) {
            $data = $this->json('GET', '/api/stations/visador/stats'.$query);
            $this->assertStatus(422);
            self::assertIsArray($data);
            self::assertSame('invalid_input', $data['error']['code']);
            self::assertStringContainsString($message, $data['error']['message'], $query);
        }
    }

    public function testRangeLimitFollowsSettings(): void
    {
        $this->login($this->createUser());
        $this->json('GET', '/api/stations/visador/stats?from=2026-01-01&to=2026-12-01');
        $this->assertStatus(200);

        $this->service(SettingsRegistry::class)->set('stats.max_query_days', 10, null);
        $data = $this->json('GET', '/api/stations/visador/stats?from=2026-11-01&to=2026-11-11');
        $this->assertStatus(422);
        self::assertIsArray($data);
        self::assertStringContainsString('11 Tage, erlaubt sind höchstens 10', $data['error']['message']);
        $this->json('GET', '/api/stations/visador/stats?from=2026-11-01&to=2026-11-10');
        $this->assertStatus(200);
    }
}
