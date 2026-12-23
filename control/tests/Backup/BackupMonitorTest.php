<?php

declare(strict_types=1);

namespace App\Tests\Backup;

use App\Backup\Application\BackupMonitor;
use App\Backup\Application\BackupReport;
use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;

final class BackupMonitorTest extends ApiTestCase
{
    private string $directory;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/backup-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->now = new \DateTimeImmutable('2026-12-23T09:00:00Z');
    }

    protected function tearDown(): void
    {
        @unlink($this->directory.'/status.json');
        rmdir($this->directory);
        parent::tearDown();
    }

    /** @param array<string, mixed>|string|null $status */
    private function report(array|string|null $status, string $enabled = '1'): BackupReport
    {
        if ($status !== null) {
            file_put_contents($this->directory.'/status.json', \is_array($status) ? json_encode($status) : $status);
        }

        return (new BackupMonitor($this->service(SettingsRegistry::class), $enabled, $this->directory.'/status.json'))->report($this->now);
    }

    public function testWithoutTargetTheReportSaysHowToSetItUp(): void
    {
        $report = $this->report(null, '');

        self::assertSame([BackupReport::STATE_WARN, 'nicht eingerichtet'], [$report->state, $report->label]);
        self::assertStringContainsString('BACKUP_REPOSITORY', $report->message);
        self::assertFalse($report->isOverdue());
    }

    public function testFreshBackupIsOkAndNamesTimeSizeAndCheck(): void
    {
        $report = $this->report(['state' => 'ok', 'last_success_at' => '2026-12-23T02:15:09Z', 'checked_at' => '2026-12-20T02:15:20Z', 'size_bytes' => 14889779, 'error' => null]);

        self::assertSame(BackupReport::STATE_OK, $report->state);
        self::assertSame('Letzte Sicherung am 23.12.2026 um 03:15 Uhr, 14,2 MB. Zuletzt vom anderen Server zurückgelesen und verglichen am 20.12.2026 um 03:15 Uhr.', $report->message);
    }

    public function testFailedAttemptIsAHintUntilTheBackupIsOverdue(): void
    {
        $status = ['state' => 'failed', 'last_success_at' => '2026-12-22T03:01:00Z', 'error' => 'Der andere Server nimmt die Sicherung nicht an.'];
        $report = $this->report($status);
        self::assertSame(BackupReport::STATE_WARN, $report->state);
        self::assertSame('Der letzte Versuch ist gescheitert: Der andere Server nimmt die Sicherung nicht an. Die letzte gelungene Sicherung ist vom 22.12.2026 um 04:01 Uhr.', $report->message);

        $this->now = new \DateTimeImmutable('2026-12-23T09:02:00Z');
        $report = $this->report($status);
        self::assertTrue($report->isOverdue(), 'Nach 30 Stunden und einer Minute gilt die Vorgabe.');
        self::assertStringContainsString('Der andere Server nimmt die Sicherung nicht an.', $report->message);
    }

    public function testLimitFollowsTheSetting(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.backup_overdue_hours', 48, null);
        self::assertFalse($this->report(['state' => 'ok', 'last_success_at' => '2026-12-21T10:00:00Z'])->isOverdue());
        self::assertTrue($this->report(['state' => 'ok', 'last_success_at' => '2026-12-21T08:00:00Z'])->isOverdue());
    }

    public function testSilentServiceBecomesOverdueWithoutAnyError(): void
    {
        $report = $this->report(['state' => 'running', 'last_success_at' => '2026-12-20T02:15:00Z']);

        self::assertTrue($report->isOverdue());
        self::assertSame('Die letzte gelungene Sicherung ist vom 20.12.2026 um 03:15 Uhr. Prüfe auf dem Server mit „deploy.sh status“, ob der Dienst „backup“ läuft.', $report->message);
    }

    public function testBeforeTheFirstBackupTheSetupTimeCounts(): void
    {
        $note = 'Die Sicherung beginnt, sobald das erste Admin-Konto angelegt ist.';
        $report = $this->report(['state' => 'waiting', 'enabled_at' => '2026-12-23T08:00:00Z', 'note' => $note]);
        self::assertSame([BackupReport::STATE_WARN, $note], [$report->state, $report->message]);

        $report = $this->report(['state' => 'waiting', 'enabled_at' => '2026-12-21T08:00:00Z']);
        self::assertTrue($report->isOverdue());
        self::assertStringContainsString('Seit der Einrichtung am 21.12.2026 um 09:00 Uhr ist keine Sicherung gelungen.', $report->message);
    }

    public function testMissingOrBrokenFileCountsFromTheDirectory(): void
    {
        touch($this->directory, $this->now->getTimestamp() - 3600);
        self::assertSame(BackupReport::STATE_WARN, $this->report(null)->state);

        file_put_contents($this->directory.'/status.json', '{"state": ');
        touch($this->directory, $this->now->getTimestamp() - 40 * 3600);
        self::assertTrue($this->report(null)->isOverdue());
    }
}
