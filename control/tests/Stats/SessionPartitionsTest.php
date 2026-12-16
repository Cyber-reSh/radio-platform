<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Settings\Application\SettingsRegistry;
use App\Stats\Domain\ListenerKeyPeriod;
use App\Stats\Domain\ListeningSession;
use App\Stats\Infrastructure\EnsurePartitionsHandler;
use App\Stats\Infrastructure\EnsurePartitionsMessage;
use App\Stats\Infrastructure\SessionPartitions;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

final class SessionPartitionsTest extends ApiTestCase
{
    public function testMigrationCoversRetentionAndTwoMonthsAhead(): void
    {
        $names = $this->service(SessionPartitions::class)->names();
        $now = new \DateTimeImmutable('first day of this month', new \DateTimeZone('UTC'));
        self::assertContains(SessionPartitions::name($now->modify('-26 months')), $names);
        self::assertContains(SessionPartitions::name($now->modify('+2 months')), $names);
        self::assertCount(29, $names);
    }

    public function testSessionPartitionForNextMonthExists(): void
    {
        Clock::set(new MockClock('2035-03-31 23:30:00', 'UTC'));
        $command = new CommandTester((new Application(self::bootKernel()))->find('app:stats:partitions'));

        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('stats_sessions_203503, stats_sessions_203504, stats_sessions_203505', $command->getDisplay());
        $names = $this->service(SessionPartitions::class)->names();
        self::assertContains('stats_sessions_203504', $names);
        self::assertNotContains('stats_sessions_203506', $names);

        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('reicht schon 2 Monate voraus', $command->getDisplay());
        self::assertSame($names, $this->service(SessionPartitions::class)->names());
    }

    public function testOtherLeadTimeFromSettingsAndSchedule(): void
    {
        Clock::set(new MockClock('2036-11-15 12:00:00', 'Europe/Berlin'));
        $this->service(SettingsRegistry::class)->set('stats.partitions_ahead_months', 4, null);
        $created = $this->service(EnsurePartitionsHandler::class)(new EnsurePartitionsMessage());

        self::assertSame(['stats_sessions_203611', 'stats_sessions_203612', 'stats_sessions_203701', 'stats_sessions_203702', 'stats_sessions_203703'], $created);
    }

    public function testRowLandsInItsMonthPartition(): void
    {
        $partitions = $this->service(SessionPartitions::class);
        $partitions->ensure(new \DateTimeImmutable('2035-07-01T00:00:00Z'), 1);
        $station = $this->createStation();
        $db = $this->service(Connection::class);
        $db->executeStatement(
            "INSERT INTO stats_sessions (station_id, listener_key, started_at, ended_at, duration_seconds, channel, streams, counted)
             VALUES (?, ?, '2035-07-31T23:59:59.500Z', '2035-08-01T00:20:00Z', 1200, 'web', '[]', true)",
            [$station->id()->toRfc4122(), str_repeat('a', 64)],
        );

        self::assertSame(1, (int) $db->fetchOne('SELECT count(*) FROM stats_sessions_203507'));
        self::assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM stats_sessions_203508'));
    }

    public function testOverlapSecondsSplitsAtBoundary(): void
    {
        $session = new ListeningSession('s', 'k', new \DateTimeImmutable('2026-12-31T23:50:00+01:00'), new \DateTimeImmutable('2027-01-01T00:20:00+01:00'));
        $midnight = new \DateTimeImmutable('2027-01-01T00:00:00+01:00');

        self::assertSame(600, $session->overlapSeconds(new \DateTimeImmutable('2026-12-31T00:00:00+01:00'), $midnight));
        self::assertSame(1200, $session->overlapSeconds($midnight, new \DateTimeImmutable('2027-01-02T00:00:00+01:00')));
        self::assertSame(0, $session->overlapSeconds(new \DateTimeImmutable('2027-01-02T00:00:00+01:00'), new \DateTimeImmutable('2027-01-03T00:00:00+01:00')));
        self::assertSame(1800, $session->durationSeconds());
    }

    public function testListenerKeyPeriodIsCheckedAndForgetsSecret(): void
    {
        $period = new ListenerKeyPeriod('2026-12', 'verschluesselt', new \DateTimeImmutable('2026-12-01'));
        $period->delete(new \DateTimeImmutable('2027-01-08'));
        self::assertNull($period->secret());
        self::assertSame('2027-01-08', $period->deletedAt()?->format('Y-m-d'));

        $this->expectExceptionMessage('Der Zeitraum „2026-13“ hat nicht die Form JJJJ-MM.');
        new ListenerKeyPeriod('2026-13', null, new \DateTimeImmutable());
    }
}
