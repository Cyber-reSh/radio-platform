<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Accounts\Domain\Membership;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Stats\Application\Aggregator;
use App\Stats\Application\ListenerKeys;
use App\Stats\Application\PeriodCloser;
use App\Stats\Domain\ListenerKeyPeriod;
use App\Stats\Infrastructure\SessionPartitions;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class PeriodCloserTest extends ApiTestCase
{
    use StatsFixtures;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
        $this->seedSessions($this->station);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testMonthClosesAfterDelay(): void
    {
        $this->at('2026-12-07 23:59:00');
        self::assertSame('2026-10', $this->closer()->latestClosable());
        self::assertSame([], $this->closer()->closeDue());

        $this->at('2026-12-08 00:00:00');
        $created = $this->closer()->closeDue();
        self::assertCount(1, $created, 'Nur November; der Dezember läuft noch');
        self::assertSame(['2026-11', 1], [$created[0]->period(), $created[0]->version()]);
        self::assertSame(1, $created[0]->figures()['totals']['sessions']);
        self::assertSame(600, $created[0]->figures()['totals']['listening_seconds']);
        self::assertSame(60, $created[0]->rules()['min_session_duration_seconds']);
        self::assertSame([], $this->closer()->closeDue(), 'Ein zweiter Lauf legt nichts an');
    }

    public function testOtherDelayFromSettings(): void
    {
        $this->service(SettingsRegistry::class)->set('stats.period_close_delay', 3, null);
        $this->at('2026-12-03 23:00:00');
        self::assertSame([], $this->closer()->closeDue());
        $this->at('2026-12-04 00:00:00');
        self::assertCount(1, $this->closer()->closeDue());
    }

    public function testLateDataDoesNotChangeVersion(): void
    {
        $this->at('2026-12-10 12:00:00');
        $version = $this->closer()->closeDue()[0];
        self::assertFalse($this->closer()->hasLateData($version));

        // Nachgeliefert: eine Sitzung am 29.11.
        $this->session($this->station, 'f', '2026-11-29 20:00:00', '2026-11-29 21:00:00', 'mp3', 'web', 'Mecklenburg-Vorpommern', 'VLC');
        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($this->station->id()->toRfc4122(), new \DateTimeImmutable('2026-11-29 20:00:00'), new \DateTimeImmutable('2026-11-29 21:00:00'));
        while ($aggregator->run() > 0) {
        }

        $this->em()->refresh($version);
        self::assertSame(1, $version->figures()['totals']['sessions'], 'Die Fassung bleibt fest');
        self::assertTrue($this->closer()->hasLateData($version));

        $this->login($this->createUser());
        $data = $this->json('GET', '/api/stations/visador/stats/versions');
        $this->assertStatus(200);
        self::assertIsArray($data);
        self::assertTrue($data['versions'][0]['late_data']);
        self::assertSame('2026-11', $data['closed_until']);
    }

    public function testNewVersionIsMarkedAndOldStaysReadable(): void
    {
        $this->at('2026-12-10 12:00:00');
        $this->closer()->closeDue();
        $this->service(SettingsRegistry::class)->set('stats.min_session_duration', 2000, null);

        $this->login($this->createUser());
        $created = $this->json('POST', '/api/operator/stats/visador/2026-11/versions', ['reason' => 'Mindestdauer geändert', 'recount' => true]);
        $this->assertStatus(201);
        self::assertIsArray($created);
        self::assertSame(2, $created['version']);

        $current = $this->json('GET', '/api/stations/visador/stats/versions/2026-11');
        self::assertIsArray($current);
        self::assertSame([2, true, 0], [$current['version'], $current['current'], $current['figures']['totals']['sessions']], 'A (1800 s) zählt mit 2000 s Mindestdauer nicht mehr');
        self::assertSame(2000, $current['rules']['min_session_duration_seconds']);

        $old = $this->json('GET', '/api/stations/visador/stats/versions/2026-11?version=1');
        self::assertIsArray($old);
        self::assertSame([1, false, 1], [$old['version'], $old['current'], $old['figures']['totals']['sessions']]);

        $list = $this->json('GET', '/api/stations/visador/stats/versions');
        self::assertIsArray($list);
        self::assertSame([[2, true], [1, false]], array_map(static fn (array $v): array => [$v['version'], $v['current']], $list['versions']));

        $audit = $this->statsDb()->fetchOne("SELECT data FROM audit_events WHERE action = 'stats.version_created'");
        self::assertIsString($audit);
        self::assertStringContainsString('Mindestdauer geändert', $audit);
    }

    /** Ohne Sitzungen ergäbe das Neuzählen lauter Nullen und löschte die Stundenwerte des Monats. */
    public function testRecountIsRefusedOnceTheSessionsAreGone(): void
    {
        $this->at('2026-12-10 12:00:00');
        $this->closer()->closeDue();
        $this->service(SessionPartitions::class)->dropBefore(new \DateTimeImmutable('2026-11-15T00:00:00Z'));
        $before = $this->statsDb()->fetchOne('SELECT count(*) FROM stats_hourly');

        $this->login($this->createUser());
        $data = $this->json('POST', '/api/operator/stats/visador/2026-11/versions', ['reason' => 'Neu zählen', 'recount' => true]);
        $this->assertStatus(409);
        self::assertIsArray($data);
        self::assertSame('sessions_deleted', $data['error']['code']);
        self::assertStringContainsString('retention.session_months', $data['error']['message']);
        self::assertSame($before, $this->statsDb()->fetchOne('SELECT count(*) FROM stats_hourly'));

        $this->json('POST', '/api/operator/stats/visador/2026-11/versions', ['reason' => 'Ohne Neuzählen', 'recount' => false]);
        $this->assertStatus(201);
    }

    public function testOnlyOperatorCreatesVersionsOfClosedMonths(): void
    {
        $this->at('2026-12-10 12:00:00');
        $this->closer()->closeDue();
        $admin = $this->createUser('admin@example.org', operator: false);
        $this->addMember($admin, $this->station, Membership::ROLE_STATION_ADMIN);
        $this->login($admin);
        $this->json('POST', '/api/operator/stats/visador/2026-11/versions', ['reason' => 'Bitte neu']);
        $this->assertStatus(403);

        $this->login($this->createUser());
        $data = $this->json('POST', '/api/operator/stats/visador/2026-12/versions', ['reason' => 'Zu früh']);
        $this->assertStatus(409);
        self::assertIsArray($data);
        self::assertStringContainsString('noch nicht abgeschlossen', $data['error']['message']);
        $this->json('GET', '/api/stations/visador/stats/versions/2026-12');
        $this->assertStatus(404);
    }

    public function testListenerKeyIsDeletedOnClose(): void
    {
        $keys = $this->service(ListenerKeys::class);
        $keys->keyFor('203.0.113.5', 'VLC', new \DateTimeImmutable('2026-11-20 12:00:00'));
        $keys->keyFor('203.0.113.5', 'VLC', new \DateTimeImmutable('2026-12-02 12:00:00'));

        $this->at('2026-12-08 00:00:00');
        $this->closer()->closeDue();
        $this->em()->clear();
        $repository = $this->em()->getRepository(ListenerKeyPeriod::class);
        $november = $repository->findOneBy(['period' => '2026-11']);
        $december = $repository->findOneBy(['period' => '2026-12']);
        self::assertInstanceOf(ListenerKeyPeriod::class, $november);
        self::assertInstanceOf(ListenerKeyPeriod::class, $december);
        self::assertNull($november->secret());
        self::assertNotNull($november->deletedAt());
        self::assertNotNull($december->secret());

        $keys->reset();
        self::assertNotSame(
            $keys->keyFor('203.0.113.5', 'VLC', new \DateTimeImmutable('2026-11-21 12:00:00')),
            $keys->keyFor('203.0.113.5', 'VLC', new \DateTimeImmutable('2026-11-21 12:00:00')),
            'Nach dem Löschen lässt sich kein Schlüssel des Monats mehr bilden',
        );
    }

    private function at(string $moment): void
    {
        Clock::set(new MockClock($moment, 'Europe/Berlin'));
    }

    private function closer(): PeriodCloser
    {
        return $this->service(PeriodCloser::class);
    }
}
