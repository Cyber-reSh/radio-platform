<?php

declare(strict_types=1);

namespace App\Tests\Alerts;

use App\Alerts\Domain\AlertSent;
use App\Alerts\Infrastructure\CheckSilenceHandler;
use App\Alerts\Infrastructure\CheckSilenceMessage;
use App\Encoder\Application\EventHandler;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** Alarm, wenn die Zuspielung verbunden ist und nur Stille sendet. */
final class SilenceCheckTest extends ApiTestCase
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
        $this->event('source_connected');
        $this->clock->sleep(3600);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    /** @param list<array{string, string}> $data */
    private function event(string $type, array $data = []): void
    {
        $this->service(EventHandler::class)->handle('visador', $type, $this->clock->now(), $data);
    }

    /** Der Encoder meldet Stille erst, wenn sie so lange anhält; diese Zeit steht in der Meldung. */
    private function silenceStarted(int $seconds = 30): void
    {
        $this->clock->sleep($seconds);
        $this->event('silence_started', [['seconds', (string) $seconds]]);
    }

    /** @return list<int> Verzögerungen der vorgemerkten Prüfungen in Millisekunden */
    private function delays(): array
    {
        $delays = [];
        foreach ($this->transport()->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof CheckSilenceMessage) {
                $delays[] = $envelope->last(DelayStamp::class)?->getDelay() ?? 0;
            }
        }

        return $delays;
    }

    /** Spielt alle vorgemerkten Prüfungen der Stille ab. */
    private function runChecks(): void
    {
        $transport = $this->transport();
        $sent = $transport->getSent();
        $transport->reset();
        foreach ($sent as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof CheckSilenceMessage) {
                $this->service(CheckSilenceHandler::class)($message);
            }
        }
    }

    private function transport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function alerts(string $kind): int
    {
        return $this->em()->getRepository(AlertSent::class)->count(['kind' => $kind]);
    }

    public function testLongSilenceSendsOneMailThatNamesTheStart(): void
    {
        $this->silenceStarted();
        self::assertSame([30000], $this->delays(), 'Vorgabe 60 Sekunden, 30 davon hat der Encoder schon gemessen.');
        $this->clock->sleep(30);
        $this->runChecks();

        self::assertEmailCount(1);
        $mail = $this->mailText();
        self::assertStringContainsString('bei Visador Radio kommt vom Sendeprogramm seit 16.12.2026 um 11:00 Uhr nur Stille, also seit 1 Minute. Die Verbindung steht.', $mail);
        self::assertStringContainsString('Stille, weil kein Ersatzprogramm hinterlegt ist', $mail);
        self::assertStringContainsString('Ausgang', $mail);
        self::assertSame(1, $this->alerts(AlertSent::SOURCE_SILENT));
        self::assertSame(0, $this->alerts(AlertSent::SOURCE_DOWN));
    }

    public function testShortSilenceSendsNoMail(): void
    {
        $this->silenceStarted();
        $this->clock->sleep(10);
        $this->event('silence_ended');
        $this->clock->sleep(20);
        $this->runChecks();

        self::assertEmailCount(0);
    }

    public function testWaitFollowsTheSettingAndCountsTheMeasuredTime(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('alerts.silence_after_seconds', 300, null);
        $this->silenceStarted(45);
        self::assertSame([255000], $this->delays());
        $this->transport()->reset();

        $settings->set('alerts.silence_after_seconds', 20, null);
        $this->silenceStarted(45);
        self::assertSame([0], $this->delays(), 'Ist die Frist schon um, prüft die Steuerung sofort.');
    }

    public function testZeroSwitchesTheAlarmOff(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.silence_after_seconds', 0, null);
        $this->silenceStarted();

        self::assertSame([], $this->delays());
    }

    public function testTestMailMentionsSilenceOnlyWhileTheAlarmIsOn(): void
    {
        $this->login($this->createUser());
        $this->json('POST', '/api/stations/visador/alerts/test');
        self::assertStringContainsString('nur Stille', $this->mailText());

        $this->service(SettingsRegistry::class)->set('alerts.silence_after_seconds', 0, null);
        $this->json('POST', '/api/stations/visador/alerts/test');
        self::assertStringNotContainsString('Stille', $this->mailText());
    }

    /** Wer den Alarm abschaltet, während eine Prüfung schon vorgemerkt ist, bekommt keine Mail mehr. */
    public function testSwitchingOffStopsAPendingCheck(): void
    {
        $this->silenceStarted();
        $this->service(SettingsRegistry::class)->set('alerts.silence_after_seconds', 0, null);
        $this->runChecks();

        self::assertEmailCount(0);
    }

    public function testAllClearFollowsOnlyAfterAnAlarm(): void
    {
        $this->event('silence_ended');
        self::assertEmailCount(0);

        $this->silenceStarted();
        $this->clock->sleep(30);
        $this->runChecks();
        $this->clock->sleep(60);
        $this->event('silence_ended');
        $this->event('silence_ended');

        self::assertEmailCount(2);
        self::assertStringContainsString('Entwarnung für Visador Radio: Seit 16.12.2026 um 11:02 Uhr kommt wieder Ton.', $this->mailText(1));
        self::assertStringContainsString('Der Alarm ging am 16.12.2026 um 11:01 Uhr raus.', $this->mailText(1));
        self::assertSame(1, $this->alerts(AlertSent::SOUND_BACK));
    }

    /** Trennt sich die Quelle während der Stille, gilt der Alarm für die getrennte Zuspielung; doppelte Mails gibt es nicht. */
    public function testDisconnectedSourceSendsNoSilenceAlarm(): void
    {
        $this->silenceStarted();
        $this->event('source_disconnected');
        $this->clock->sleep(30);
        $this->runChecks();

        self::assertSame(0, $this->alerts(AlertSent::SOURCE_SILENT));
    }

    /** Verbindet sich eine stumme Quelle neu, meldet der Encoder die Stille erneut; nur die neue Meldung zählt. */
    public function testReconnectWithSilenceStartsTheWaitAgain(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.silence_after_seconds', 120, null);
        $this->silenceStarted();
        $this->event('source_disconnected');
        $this->clock->sleep(5);
        $this->event('source_connected');
        $this->silenceStarted();
        $first = $this->transport()->getSent();
        $messages = array_values(array_filter(array_map(static fn ($e): object => $e->getMessage(), $first), static fn (object $m): bool => $m instanceof CheckSilenceMessage));
        self::assertCount(2, $messages);

        $this->service(CheckSilenceHandler::class)($messages[0]);
        self::assertEmailCount(0);
        $this->clock->sleep(90);
        $this->service(CheckSilenceHandler::class)($messages[1]);
        self::assertEmailCount(1);
    }

    public function testRepeatIntervalLimitsTheAlarms(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.repeat_interval_seconds', 300, null);
        for ($i = 0; $i < 4; ++$i) {
            $this->silenceStarted();
            $this->clock->sleep(30);
            $this->runChecks();
            $this->event('silence_ended');
            $this->clock->sleep(40);
        }

        // Alarme wären nach 60, 160, 260 und 360 Sekunden fällig; der vierte liegt 300 Sekunden nach dem ersten.
        self::assertSame(2, $this->alerts(AlertSent::SOURCE_SILENT));
        self::assertSame(2, $this->alerts(AlertSent::SOUND_BACK));
    }

    /** Bleibt es still, erinnert die Plattform im selben Abstand wie beim Ausfall der Zuspielung. */
    public function testOngoingSilenceIsReminded(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.reminder_interval_minutes', 45, null);
        $this->silenceStarted();
        $this->clock->sleep(30);
        $this->runChecks();
        self::assertSame([2700000], $this->delays());
        self::assertStringContainsString("Bleibt es still, kommt alle 45 Minuten eine Erinnerung.\n\nViele Grüße", $this->mailText());

        $this->clock->sleep(2700);
        $this->runChecks();
        self::assertSame(2, $this->alerts(AlertSent::SOURCE_SILENT));
        self::assertStringContainsString('seit 16.12.2026 um 11:00 Uhr nur Stille, also seit 46 Minuten.', $this->mailText(1));

        $this->event('silence_ended');
        $this->clock->sleep(2700);
        $this->runChecks();
        self::assertSame(2, $this->alerts(AlertSent::SOURCE_SILENT));
        self::assertSame([], $this->delays());
    }

    /** Issue 182: Kommt „wieder Ton“ verspätet an und ist es seitdem erneut still, gibt es keine Entwarnung. */
    public function testLateSoundReportGivesNoAllClear(): void
    {
        $this->silenceStarted();
        $this->clock->sleep(30);
        $this->runChecks();
        self::assertSame(1, $this->alerts(AlertSent::SOURCE_SILENT));

        $this->service(EventHandler::class)->handle('visador', 'silence_ended', $this->clock->now()->modify('-120 seconds'), []);
        self::assertSame(0, $this->alerts(AlertSent::SOUND_BACK));
    }

    public function testPullStationMailNamesTheStreamOfTheSource(): void
    {
        $this->station->configureSource(Station::SOURCE_PULL, Station::PROTOCOL_ICECAST, 'https://stream.example.org/live.mp3');
        $this->em()->flush();
        $this->silenceStarted();
        $this->clock->sleep(30);
        $this->runChecks();

        $mail = $this->mailText();
        self::assertStringContainsString('bei Visador Radio liefert der Stream der Quelle seit 16.12.2026 um 11:00 Uhr nur Stille', $mail);
        self::assertStringNotContainsString('Sendeprogramm', $mail);
        self::assertStringNotContainsString('stream.example.org', $mail);
    }

    /** Eine Warnung zwischen Alarm und Rückkehr verschluckte früher die Entwarnung der Zuspielung. */
    public function testOtherAlertsDoNotHideTheAllClearOfTheSource(): void
    {
        foreach ([AlertSent::SOURCE_REJECTED, AlertSent::SOURCE_SILENT] as $kind) {
            $this->em()->persist(new AlertSent($this->station, AlertSent::SOURCE_DOWN, $this->clock->now(), ['alarm@example.org']));
            $this->clock->sleep(10);
            $this->em()->persist(new AlertSent($this->station, $kind, $this->clock->now(), ['alarm@example.org']));
            $this->em()->flush();
            $this->clock->sleep(10);
            $before = $this->alerts(AlertSent::SOURCE_BACK);
            $this->event('source_connected');
            self::assertSame($before + 1, $this->alerts(AlertSent::SOURCE_BACK), $kind);
            $this->clock->sleep(10);
        }
    }
}
