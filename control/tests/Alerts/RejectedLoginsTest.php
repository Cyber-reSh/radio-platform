<?php

declare(strict_types=1);

namespace App\Tests\Alerts;

use App\Alerts\Domain\AlertSent;
use App\Encoder\Application\EventHandler;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/** Häufen sich abgelehnte Anmeldungen der Zuspielung, geht eine Warnung an die Alarm-Kontakte (Issue 59). */
final class RejectedLoginsTest extends ApiTestCase
{
    private MockClock $clock;
    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-16 10:00:00', 'Europe/Berlin');
        Clock::set($this->clock);
        $this->station = $this->createStation('visador');
        $this->station->setAlertEmails(['alarm@example.org']);
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    private function rejected(int $times, string $address = '203.0.113.9', int $pauseSeconds = 5): void
    {
        for ($i = 0; $i < $times; ++$i) {
            $this->service(EventHandler::class)->handle('visador', 'source_rejected', $this->clock->now(), [['user', 'source'], ['address', $address]]);
            $this->clock->sleep($pauseSeconds);
        }
    }

    private function alerts(): int
    {
        return $this->em()->getRepository(AlertSent::class)->count(['kind' => AlertSent::SOURCE_REJECTED]);
    }

    public function testFewRejectionsSendNoMail(): void
    {
        $this->rejected(9);

        self::assertEmailCount(0);
        self::assertSame(0, $this->alerts());
    }

    public function testMailNamesTheAccessOfTheReserve(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->service(EventHandler::class)->handle('visador', 'source_rejected', $this->clock->now(), [['user', 'source'], ['address', '203.0.113.9'], ['access', 'reserve']]);
        }
        $mail = $this->mailText();
        self::assertStringContainsString('10 Anmeldungen am Zugang der Reservequelle abgelehnt', $mail);
        self::assertStringContainsString('Stimmen Server, Port, Mountpoint und Passwort im Sendeprogramm?', $mail);
    }

    public function testManyRejectionsSendOneMailWithCountAndAddress(): void
    {
        $this->rejected(10);

        self::assertEmailCount(1);
        $mail = $this->mailText();
        self::assertStringContainsString('bei Visador Radio hat die Plattform in den letzten 10 Minuten 10 Anmeldungen der Zuspielung abgelehnt', $mail);
        self::assertStringContainsString('203.0.113.9', $mail);
        self::assertStringContainsString('Reiter „Zuspielung“', $mail);
        self::assertSame(1, $this->alerts());

        $this->rejected(15);
        self::assertEmailCount(1, null, 'Bis zum Abstand zwischen Alarmen bleibt es bei einer Mail.');
    }

    public function testThresholdAndWindowFollowSettings(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('alerts.rejected_logins_threshold', 3, null);
        $settings->set('alerts.rejected_logins_window_seconds', 60, null);

        $this->rejected(2);
        $this->clock->sleep(120);
        $this->rejected(2);
        self::assertEmailCount(0, null, 'Je Fenster von 60 Sekunden waren es nur zwei.');

        $this->rejected(1);
        self::assertEmailCount(1);
        self::assertStringContainsString('in der letzten Minute 3 Anmeldungen', $this->mailText());
    }

    public function testThresholdZeroSwitchesTheWarningOff(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.rejected_logins_threshold', 0, null);
        $this->rejected(50);

        self::assertEmailCount(0);
    }
}
