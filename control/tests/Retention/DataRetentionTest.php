<?php

declare(strict_types=1);

namespace App\Tests\Retention;

use App\Encoder\Application\SourceState;
use App\Encoder\Domain\SourceEvent;
use App\Retention\Application\DataRetention;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Stats\Infrastructure\SessionPartitions;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

/** Täglicher Aufräumlauf: Jede Tabelle hat ihre Frist, und was einen Zustand trägt, bleibt. */
final class DataRetentionTest extends ApiTestCase
{
    private const NOW = '2026-12-24T03:00:00Z';

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
    }

    public function testAddressesLeaveBeforeTheEvents(): void
    {
        $this->event(SourceEvent::REJECTED, 2, ['address' => '203.0.113.7', 'reason' => 'password']);
        $old = $this->event(SourceEvent::REJECTED, 8, ['address' => '203.0.113.8', 'reason' => 'password']);
        $this->clean();
        self::assertSame(['{"reason": "password"}'], $this->db()->fetchFirstColumn('SELECT data FROM source_events WHERE id = ?', [$old]));
        self::assertSame(1, $this->rows("source_events WHERE data->>'address' = '203.0.113.7'"));

        $this->set('retention.source_address_days', 1);
        $this->clean();
        self::assertSame(0, $this->rows("source_events WHERE jsonb_exists(data, 'address')"));
        self::assertSame(2, $this->rows('source_events'));
    }

    /** Aus dem letzten Ereignis jeder Art liest die Plattform, ob eine Quelle verbunden ist. */
    public function testSourceEventsGoButTheLatestStateStays(): void
    {
        foreach ([400, 300, 200] as $days) {
            $this->event(SourceEvent::DISCONNECTED, $days + 1);
            $this->event(SourceEvent::CONNECTED, $days);
            $this->event(SourceEvent::METADATA, $days);
        }
        $this->event(SourceEvent::METADATA, 10);
        $this->clean();
        self::assertSame(
            [['type' => 'metadata', 'n' => 1], ['type' => 'source_connected', 'n' => 1], ['type' => 'source_disconnected', 'n' => 1]],
            $this->db()->fetchAllAssociative('SELECT type, count(*) AS n FROM source_events GROUP BY 1 ORDER BY 1'),
        );
        self::assertTrue($this->service(SourceState::class)->isConnected($this->station), 'Eine Quelle, die seit 200 Tagen verbunden ist, bleibt verbunden.');
    }

    /** Die Sendemeldung rechnet die Sendezeit eines Quartals bis drei Monate später aus den Verbindungen. */
    public function testConnectionsStayLongerThanReportedTitles(): void
    {
        foreach ([190, 100, 5] as $days) {
            $this->event(SourceEvent::CONNECTED, $days);
            $this->event(SourceEvent::METADATA, $days);
        }
        $this->clean();
        self::assertSame([1, 3], [$this->rows("source_events WHERE type = 'metadata'"), $this->rows("source_events WHERE type = 'source_connected'")]);
        $this->set('retention.source_state_days', 30);
        $this->clean();
        self::assertSame(1, $this->rows("source_events WHERE type = 'source_connected'"));
    }

    public function testTitlesStayAsLongAsConfiguredAndTheRunningOneAlways(): void
    {
        $this->play(800, 800);
        $this->play(700, 700);
        $this->play(900, null);
        $this->clean();
        self::assertSame(2, $this->rows('track_plays'));
        $this->set('retention.track_play_days', 100);
        $this->clean();
        self::assertSame(1, $this->rows('track_plays WHERE ended_at IS NULL'));
        self::assertSame(1, $this->rows('track_plays'));
    }

    public function testExpiredLinksDisappear(): void
    {
        $user = $this->createUser();
        foreach ([1, 8] as $days) {
            $this->db()->insert('password_resets', ['id' => $this->id(), 'token_hash' => hash('sha256', 'r'.$days), 'user_id' => $user->id()->toRfc4122(), 'expires_at' => $this->ago($days)]);
            $this->db()->insert('login_links', ['id' => $this->id(), 'token_hash' => hash('sha256', 'l'.$days), 'user_id' => $user->id()->toRfc4122(), 'created_at' => $this->ago($days), 'expires_at' => $this->ago($days)]);
        }
        // Offen, vor Kurzem und vor Langem abgelaufen, vor Langem angenommen.
        foreach ([['offen', -5, null], ['kurz', 10, null], ['lang', 31, null], ['angenommen', -1, 40]] as [$name, $expired, $accepted]) {
            $this->db()->insert('invitations', [
                'id' => $this->id(), 'token_hash' => hash('sha256', $name), 'email' => $name.'@example.org', 'station_id' => $this->station->id()->toRfc4122(), 'role' => 'station_team',
                'expires_at' => $this->ago($expired), 'accepted_at' => $accepted === null ? null : $this->ago($accepted), 'created_at' => $this->ago(50),
            ]);
        }
        $this->clean();
        self::assertSame([1, 1], [$this->rows('password_resets'), $this->rows('login_links')]);
        self::assertSame(['kurz@example.org', 'offen@example.org'], $this->db()->fetchFirstColumn('SELECT email FROM invitations ORDER BY email'));
    }

    /** Links aus Monatsmails tragen die Adresse des Empfängers; von Hand angelegte Freigaben bleiben als Nachweis. */
    public function testExpiredLinksFromMonthlyMailsDisappear(): void
    {
        foreach ([['gültig', -5, true], ['kurz', 10, true], ['lang', 31, true], ['von Hand', 400, false]] as [$label, $expired, $byMail]) {
            $this->db()->insert('report_shares', [
                'id' => $this->id(), 'station_id' => $this->station->id()->toRfc4122(), 'period' => '2026-10', 'token_hash' => hash('sha256', $label), 'label' => $label,
                'created_by' => 'betrieb@example.org', 'created_at' => $this->ago(500), 'expires_at' => $this->ago($expired), 'by_mail' => $byMail ? 'true' : 'false',
            ]);
        }
        $this->clean();
        self::assertEqualsCanonicalizing(['gültig', 'kurz', 'von Hand'], $this->db()->fetchFirstColumn('SELECT label FROM report_shares'));
        $this->set('retention.report_mail_link_days', 5);
        $this->clean();
        self::assertEqualsCanonicalizing(['gültig', 'von Hand'], $this->db()->fetchFirstColumn('SELECT label FROM report_shares'));
    }

    /** Aus der letzten Mail jeder Art folgt, ob noch eine Entwarnung aussteht. */
    public function testMailLogsKeepTheLatestOfEachKind(): void
    {
        foreach ([['source_down', 500], ['source_down', 400], ['source_back', 399]] as [$kind, $days]) {
            $this->db()->insert('alerts_sent', ['id' => $this->id(), 'station_id' => $this->station->id()->toRfc4122(), 'kind' => $kind, 'sent_at' => $this->ago($days), 'recipients' => '[]']);
        }
        foreach (['backup_alerts' => 'overdue', 'ingest_alerts' => 'silent'] as $table => $kind) {
            foreach ([500, 400] as $days) {
                $this->db()->insert($table, ['id' => $this->id(), 'kind' => $kind, 'sent_at' => $this->ago($days), 'recipients' => '[]']);
            }
        }
        $this->clean();
        self::assertSame(['source_back', 'source_down'], $this->db()->fetchFirstColumn('SELECT kind FROM alerts_sent ORDER BY kind'));
        self::assertSame([1, 1], [$this->rows('backup_alerts'), $this->rows('ingest_alerts')]);
    }

    public function testAuditCoversAndConnectionsFollowTheirSetting(): void
    {
        foreach ([10, 800] as $days) {
            $this->db()->insert('audit_events', ['id' => $this->id(), 'action' => 'auth.login', 'subject_type' => 'user', 'data' => '{}', 'created_at' => $this->ago($days)]);
            $this->db()->insert('cover_art', ['lookup_key' => 'k'.$days, 'url' => null, 'source' => 'itunes', 'looked_up_at' => $this->ago($days)]);
            $this->db()->insert('stats_connections', [
                'node' => 'origin', 'line_hash' => hash('sha256', (string) $days), 'station_id' => $this->station->id()->toRfc4122(), 'started_at' => $this->ago($days), 'ended_at' => $this->ago($days),
                'listener_key' => str_repeat('a', 64), 'channel' => 'web', 'player' => 'VLC', 'device' => 'desktop', 'created_at' => $this->ago($days),
            ]);
        }
        $this->clean();
        self::assertSame([1, 1, 1], [$this->rows("audit_events WHERE action = 'auth.login'"), $this->rows('cover_art'), $this->rows('stats_connections')]);
        foreach (['retention.audit_days' => 3000, 'retention.cover_days' => 9, 'retention.connection_days' => 14] as $key => $value) {
            $this->set($key, $value);
        }
        $this->clean();
        self::assertSame([1, 0, 1], [$this->rows("audit_events WHERE action = 'auth.login'"), $this->rows('cover_art'), $this->rows('stats_connections')]);
    }

    public function testSessionsLeaveByWholeMonths(): void
    {
        $partitions = $this->service(SessionPartitions::class);
        $partitions->ensure(new \DateTimeImmutable('2024-09-15T00:00:00Z'), 30);
        $this->clean();
        self::assertSame('stats_sessions_202411', $partitions->names()[0], 'Laufender Monat und 25 davor');
        $this->set('retention.session_months', 13);
        $this->clean();
        self::assertSame('stats_sessions_202511', $partitions->names()[0]);
        self::assertContains('stats_sessions_202612', $partitions->names());
    }

    private function clean(): void
    {
        (new DataRetention($this->db(), $this->service(SettingsRegistry::class), new MockClock(self::NOW), $this->service(SessionPartitions::class), new NullLogger()))->run();
    }

    private function set(string $key, int $value): void
    {
        $this->service(SettingsRegistry::class)->set($key, $value, null);
    }

    /** @param array<string, mixed> $data */
    private function event(string $type, int $daysAgo, array $data = []): string
    {
        $id = $this->id();
        $this->db()->insert('source_events', ['id' => $id, 'station_id' => $this->station->id()->toRfc4122(), 'type' => $type, 'occurred_at' => $this->ago($daysAgo), 'data' => json_encode($data, \JSON_THROW_ON_ERROR)]);

        return $id;
    }

    private function play(int $startedDaysAgo, ?int $endedDaysAgo): void
    {
        $this->db()->insert('track_plays', [
            'id' => $this->id(), 'station_id' => $this->station->id()->toRfc4122(), 'artist' => 'Beispiel', 'title' => 'Titel', 'raw_title' => 'Beispiel - Titel', 'extra' => '{}',
            'started_at' => $this->ago($startedDaysAgo), 'ended_at' => $endedDaysAgo === null ? null : $this->ago($endedDaysAgo),
        ]);
    }

    private function ago(int $days): string
    {
        return (new \DateTimeImmutable(self::NOW))->modify(\sprintf('%+d days', -$days))->format('Y-m-d H:i:sP');
    }

    private function id(): string
    {
        return Uuid::v7()->toRfc4122();
    }

    private function rows(string $from): int
    {
        return (int) $this->db()->fetchOne('SELECT count(*) FROM '.$from);
    }

    private function db(): Connection
    {
        return $this->em()->getConnection();
    }
}
