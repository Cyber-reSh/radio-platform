<?php

declare(strict_types=1);

namespace App\Tests\Reports;

use App\Accounts\Domain\Membership;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;

final class SharedReportTest extends ApiTestCase
{
    use ReportFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->closedNovember($this->createStation('visador'));
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testShareExpires(): void
    {
        $this->service(SettingsRegistry::class)->set('reports.share_default_days', 3, null);
        $this->login($this->createUser());
        $share = $this->json('POST', '/api/stations/visador/reports/2026-11/shares', ['label' => 'Autohaus Muster']);
        $this->assertStatus(201);
        self::assertIsArray($share);
        self::assertSame('2026-12-13T12:00:00+01:00', $share['expires_at']);
        self::assertMatchesRegularExpression('~/shared#[a-f0-9]{64}$~', $share['url']);
        $token = substr($share['url'], -64);

        // Der Link gilt ohne Anmeldung, auch für das PDF.
        $this->client->getCookieJar()->clear();
        $report = $this->json('GET', '/api/shared', null, ['X-Link-Token' => $token]);
        $this->assertStatus(200);
        self::assertSame('/api/shared/report.pdf', $report['pdf_url'], 'Die Adressen der Antwort tragen kein Token (Issue 71).');
        self::assertIsArray($report);
        self::assertSame('Visador Radio', $report['station']['name']);
        self::assertSame('noindex', $this->client->getResponse()->headers->get('X-Robots-Tag'));
        $this->client->request('GET', '/api/shared/report.pdf', [], [], ['HTTP_X_LINK_TOKEN' => $token]);
        $this->assertStatus(200);
        // Links aus der Zeit davor tragen das Token im Pfad und gelten weiter.
        $this->client->request('GET', '/api/shared/'.$token.'/report.pdf');
        $this->assertStatus(200);
        $this->json('GET', '/api/shared');
        $this->assertStatus(404);
        // Andere Bereiche bleiben geschützt.
        $this->json('GET', '/api/stations/visador/reports/2026-11');
        $this->assertStatus(401);

        $this->at('2026-12-13 12:00:00');
        $expired = $this->json('GET', '/api/shared', null, ['X-Link-Token' => $token]);
        $this->assertStatus(404);
        self::assertSame('Diese Freigabe ist abgelaufen. Frag beim Sender nach einem neuen Link.', $expired['error']['message']);
        $this->client->request('GET', '/api/shared/report.pdf', [], [], ['HTTP_X_LINK_TOKEN' => $token]);
        $this->assertStatus(404);

        $wrong = $this->json('GET', '/api/shared', null, ['X-Link-Token' => str_repeat('a', 64)]);
        $this->assertStatus(404);
        self::assertStringContainsString('vollständig kopiert', $wrong['error']['message']);
    }

    public function testShareLimitsAndRevoke(): void
    {
        $this->service(SettingsRegistry::class)->set('reports.share_max_days', 14, null);
        $this->login($this->createUser());
        $this->json('POST', '/api/stations/visador/reports/2026-11/shares', ['days' => 15]);
        $this->assertStatus(422);
        $this->json('POST', '/api/stations/visador/reports/2026-10/shares', ['days' => 5]);
        $this->assertStatus(404, 'Oktober ist ohne Daten und hat keine Fassung');

        $share = $this->json('POST', '/api/stations/visador/reports/2026-11/shares', ['days' => 14]);
        $this->assertStatus(201);
        self::assertIsArray($share);
        $list = $this->json('GET', '/api/stations/visador/shares');
        self::assertIsArray($list);
        self::assertCount(1, $list['shares']);
        self::assertArrayNotHasKey('url', $list['shares'][0], 'Der Link steht nur in der Antwort beim Anlegen');
        self::assertTrue($list['shares'][0]['active']);

        $this->json('DELETE', '/api/stations/visador/shares/'.$share['id']);
        $this->assertStatus(204);
        $revoked = $this->json('GET', '/api/shared', null, ['X-Link-Token' => substr($share['url'], -64)]);
        $this->assertStatus(404);
        self::assertStringContainsString('zurückgezogen', $revoked['error']['message']);
    }

    public function testTeamSeesSharesButCannotCreate(): void
    {
        $team = $this->createUser('team@example.org', operator: false);
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        $this->addMember($team, $station, Membership::ROLE_STATION_TEAM);
        $this->login($team);
        $this->json('GET', '/api/stations/visador/shares');
        $this->assertStatus(200);
        $this->json('POST', '/api/stations/visador/reports/2026-11/shares', ['days' => 5]);
        $this->assertStatus(403);
    }
}
