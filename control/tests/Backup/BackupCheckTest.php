<?php

declare(strict_types=1);

namespace App\Tests\Backup;

use App\Backup\Application\BackupCheck;
use App\Backup\Application\BackupMonitor;
use App\Backup\Domain\BackupAlert;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\Mailer;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\MockClock;

/** Mails an die Betreiber über die Sicherung auf einem anderen Server. */
final class BackupCheckTest extends ApiTestCase
{
    private MockClock $clock;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-23T09:00:00Z');
        $this->file = sys_get_temp_dir().'/backup-status-'.bin2hex(random_bytes(6)).'.json';
        $this->createUser('zweite@example.org');
        $this->createUser('betrieb@example.org');
        $this->createUser('sender@example.org', false);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    /** @param array<string, mixed> $status */
    private function check(array $status, string $enabled = '1'): ?string
    {
        file_put_contents($this->file, json_encode($status));
        $settings = $this->service(SettingsRegistry::class);

        return (new BackupCheck($this->em(), $this->service(Mailer::class), $settings, $this->clock, new BackupMonitor($settings, $enabled, $this->file)))->run();
    }

    public function testOverdueBackupMailsAllOperatorsOnceAndRemindsLater(): void
    {
        $status = ['state' => 'failed', 'last_success_at' => '2026-12-21T02:15:00Z', 'error' => 'Der andere Server nimmt die Sicherung nicht an. Grund: Access Denied.'];
        self::assertSame(BackupAlert::OVERDUE, $this->check($status));
        self::assertEmailCount(1);
        $mail = $this->mailText();
        self::assertStringContainsString('Die letzte gelungene Sicherung ist vom 21.12.2026 um 03:15 Uhr. Der letzte Versuch ist gescheitert: Der andere Server nimmt die Sicherung nicht an. Grund: Access Denied.', $mail);
        self::assertStringContainsString('alle 24 Stunden', $mail);
        $alert = $this->em()->getRepository(BackupAlert::class)->findOneBy([]);
        self::assertSame(['betrieb@example.org', 'zweite@example.org'], $alert?->recipients());

        $this->clock->sleep(23 * 3600);
        self::assertNull($this->check($status), 'Vor Ablauf des Abstands geht keine zweite Mail raus.');
        $this->clock->sleep(3600);
        self::assertSame(BackupAlert::OVERDUE, $this->check($status));
    }

    public function testReminderFollowsTheSetting(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.backup_repeat_hours', 3, null);
        $status = ['state' => 'ok', 'last_success_at' => '2026-12-20T02:15:00Z'];
        self::assertSame(BackupAlert::OVERDUE, $this->check($status));
        $this->clock->sleep(3 * 3600);
        self::assertSame(BackupAlert::OVERDUE, $this->check($status));
    }

    public function testAllClearFollowsTheNextSuccessfulBackupOnce(): void
    {
        self::assertSame(BackupAlert::OVERDUE, $this->check(['state' => 'failed', 'last_success_at' => '2026-12-21T02:15:00Z', 'error' => 'x']));
        $this->clock->sleep(3600);
        $status = ['state' => 'ok', 'last_success_at' => '2026-12-23T09:40:00Z', 'error' => null];
        self::assertSame(BackupAlert::RECOVERED, $this->check($status));
        self::assertStringContainsString('Letzte Sicherung am 23.12.2026 um 10:40 Uhr', $this->mailText(1));
        self::assertNull($this->check($status));
    }

    public function testHigherLimitIsNoAllClear(): void
    {
        $status = ['state' => 'failed', 'last_success_at' => '2026-12-21T02:15:00Z', 'error' => 'x'];
        self::assertSame(BackupAlert::OVERDUE, $this->check($status));
        $this->service(SettingsRegistry::class)->set('alerts.backup_overdue_hours', 720, null);
        self::assertNull($this->check($status), 'Ohne neue Sicherung gibt es keine Entwarnung.');
    }

    public function testFreshBackupAndMissingSetupSendNothing(): void
    {
        self::assertNull($this->check(['state' => 'ok', 'last_success_at' => '2026-12-23T02:15:00Z']));
        self::assertNull($this->check(['state' => 'failed', 'last_success_at' => '2026-12-01T02:15:00Z'], ''));
        self::assertEmailCount(0);
    }
}
