<?php

declare(strict_types=1);

namespace App\Tests\Alerts;

use App\Accounts\Domain\Membership;
use App\Alerts\Domain\AlertSent;
use App\Alerts\Infrastructure\CheckSourceDownHandler;
use App\Alerts\Infrastructure\CheckSourceDownMessage;
use App\Encoder\Application\EventHandler;
use App\Encoder\Domain\SourceEvent;
use App\Encoder\Domain\TrackPlay;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\SpamFolderNotice;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class SourceDownCheckTest extends ApiTestCase
{
    private MockClock $clock;
    private Station $station;
    /** @var list<array{CheckSourceDownMessage, int}> vorgemerkte Prüfungen mit dem Zeitpunkt, zu dem sie fällig sind */
    private array $pending = [];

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

    /** Meldung des Encoders; `$ago` Sekunden alt, wenn sie erst nach einem Ausfall der Steuerung ankommt. */
    private function event(string $type, int $ago = 0): void
    {
        $this->service(EventHandler::class)->handle('visador', $type, $this->clock->now()->modify(\sprintf('-%d seconds', $ago)), []);
        $this->collectChecks();
    }

    /** Merkt sich neu verschickte Prüfungen mit dem Zeitpunkt, zu dem der Worker sie abholt. */
    private function collectChecks(): void
    {
        foreach ($this->transport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof CheckSourceDownMessage) {
                $this->pending[] = [$message, $this->clock->now()->getTimestamp() + intdiv($envelope->last(DelayStamp::class)?->getDelay() ?? 0, 1000)];
            }
        }
        $this->transport()->reset();
    }

    /** Spielt die verzögerten Prüfungen ab, die bis jetzt fällig sind, so wie der Worker es täte. */
    private function runDueChecks(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $due = array_filter($this->pending, static fn (array $entry): bool => $entry[1] <= $now);
        $this->pending = array_values(array_diff_key($this->pending, $due));
        foreach ($due as [$message]) {
            $this->service(CheckSourceDownHandler::class)($message);
            $this->collectChecks();
        }
    }

    /** Lässt die Uhr laufen und spielt dabei alle zehn Sekunden ab, was fällig wird. */
    private function pass(int $seconds): void
    {
        for ($i = 0; $i < $seconds; $i += 10) {
            $this->clock->sleep(10);
            $this->runDueChecks();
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

    /** @return list<string> */
    private function recipientsOf(int $index): array
    {
        $message = self::getMailerMessage($index);
        self::assertInstanceOf(Email::class, $message);

        return array_values(array_map(static fn (Address $a): string => $a->getAddress(), $message->getTo()));
    }

    public function testShortDisconnectSendsNoMail(): void
    {
        $this->event('source_disconnected');
        $this->clock->sleep(30);
        $this->event('source_connected');
        $this->clock->sleep(30);
        $this->runDueChecks();

        self::assertEmailCount(0);
        self::assertSame(0, $this->alerts(AlertSent::SOURCE_DOWN));
    }

    public function testLongDisconnectSendsOneMail(): void
    {
        $this->event('source_disconnected');
        $this->clock->sleep(60);
        $this->runDueChecks();

        self::assertEmailCount(1);
        $mail = $this->mailText();
        self::assertStringContainsString('bei Visador Radio ist die Zuspielung vom Sendeprogramm seit 16.12.2026 um 10:00 Uhr getrennt', $mail);
        self::assertStringContainsString('Stille, weil kein Ersatzprogramm hinterlegt ist', $mail);
        self::assertStringContainsString('Läuft das Sendeprogramm', $mail);
        self::assertSame(['alarm@example.org'], $this->recipientsOf(0));
        self::assertSame(1, $this->alerts(AlertSent::SOURCE_DOWN));
    }

    /** Issue 176: Die Mail sagt, ob die Reservequelle übernommen hat, und wenn nicht, warum. */
    public function testMailTellsWhetherTheReserveTookOver(): void
    {
        $this->station->configureReserve(Station::RESERVE_PULL, 'https://example.org/reserve.mp3');
        $this->em()->flush();
        $this->event('reserve_connected');
        $this->event('reserve_silence_ended');
        $this->event('source_disconnected');
        $this->clock->sleep(60);
        $this->runDueChecks();
        $mail = $this->mailText();
        self::assertStringContainsString("Was die Hörer gerade hören: die Reservequelle.\n\nBitte prüfe:", $mail);
        self::assertStringNotContainsString('Ersatzprogramm', $mail);

        $this->event('source_connected');
        $this->event('reserve_silence_started');
        $this->clock->sleep(3600);
        $this->event('source_disconnected');
        $this->clock->sleep(60);
        $this->runDueChecks();
        self::assertStringContainsString("Stille, weil kein Ersatzprogramm hinterlegt ist. Auch die Reservequelle liefert nur Stille.\n\nBitte prüfe:", $this->lastMailText());

        $this->event('source_connected');
        $this->event('reserve_disconnected');
        $this->clock->sleep(3600);
        $this->event('source_disconnected');
        $this->clock->sleep(60);
        $this->runDueChecks();
        self::assertStringContainsString("Stille, weil kein Ersatzprogramm hinterlegt ist. Die Reservequelle ist nicht verbunden.\n\nBitte prüfe:", $this->lastMailText());
    }

    private function lastMailText(): string
    {
        $messages = self::getMailerMessages();
        $mail = end($messages);
        self::assertInstanceOf(Email::class, $mail);

        return (string) $mail->getTextBody();
    }

    /** Issue 144: Bei einer abgeholten Quelle nennt die Mail die Quelladresse als Ursache, ein Sendeprogramm gibt es dort nicht. */
    public function testPullStationMailNamesTheSourceAddress(): void
    {
        $this->station->configureSource(Station::SOURCE_PULL, Station::PROTOCOL_ICECAST, 'https://stream.example.org/live.mp3');
        $this->em()->flush();

        $this->event('source_disconnected');
        $this->clock->sleep(60);
        $this->runDueChecks();

        self::assertEmailCount(1);
        $mail = $this->mailText();
        self::assertStringContainsString('bei Visador Radio erreicht die Plattform den Stream der Quelle seit 16.12.2026 um 10:00 Uhr nicht mehr, also seit 1 Minute.', $mail);
        self::assertStringContainsString('Läuft der Stream unter der eingetragenen Adresse?', $mail);
        self::assertStringContainsString('Die Plattform verbindet sich von selbst wieder', $mail);
        self::assertStringNotContainsString('Sendeprogramm', $mail);
        self::assertStringNotContainsString('Passwort', $mail);
        self::assertStringNotContainsString('stream.example.org', $mail);

        $this->event('source_connected');
        self::assertEmailCount(2);
        self::assertStringContainsString('Entwarnung für Visador Radio: Die Zuspielung läuft seit 16.12.2026 um 10:01 Uhr wieder.', $this->mailText(1));
    }

    public function testFlappingSourceSendsAtMostOneMailPerRepeatInterval(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->event('source_disconnected');
            $this->clock->sleep(70);
            $this->runDueChecks();
            $this->event('source_connected');
            $this->clock->sleep(20);
        }

        self::assertSame(1, $this->alerts(AlertSent::SOURCE_DOWN), 'Innerhalb von 15 Minuten geht ein Alarm raus.');
        self::assertSame(1, $this->alerts(AlertSent::SOURCE_BACK), 'Auf den einen Alarm folgt eine Entwarnung.');
        self::assertEmailCount(2);
    }

    public function testRepeatIntervalFollowsSetting(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.repeat_interval_seconds', 120, null);
        for ($i = 0; $i < 3; ++$i) {
            $this->event('source_disconnected');
            $this->clock->sleep(70);
            $this->runDueChecks();
            $this->event('source_connected');
            $this->clock->sleep(20);
        }

        // Alarme bei 70 s und 250 s; bei 160 s liegt der erste erst 90 s zurück.
        self::assertSame(2, $this->alerts(AlertSent::SOURCE_DOWN), 'Nach 120 Sekunden darf der nächste Alarm raus.');
    }

    /** Issue 183: Dauert der Ausfall an, erinnert die Plattform daran; die Mail nennt den Abstand. */
    public function testLongOutageIsRemindedInTheConfiguredInterval(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.reminder_interval_minutes', 30, null);
        $this->event('source_disconnected');
        $this->pass(60);
        self::assertStringContainsString("Bleibt sie weg, kommt alle 30 Minuten eine Erinnerung.\n\nViele Grüße", $this->mailText());

        $this->pass(1790);
        self::assertSame(1, $this->alerts(AlertSent::SOURCE_DOWN), 'Vor Ablauf der 30 Minuten kommt keine Erinnerung.');
        $this->pass(10);
        self::assertSame(2, $this->alerts(AlertSent::SOURCE_DOWN));
        $reminder = self::getMailerMessage(1);
        self::assertInstanceOf(Email::class, $reminder);
        self::assertSame('Visador Radio: Die Zuspielung ist weiter getrennt', $reminder->getSubject());
        self::assertStringContainsString('seit 16.12.2026 um 10:00 Uhr getrennt, also seit 31 Minuten.', $this->mailText(1));

        $this->pass(5400);
        self::assertSame(5, $this->alerts(AlertSent::SOURCE_DOWN));
        self::assertStringContainsString('also seit 2 Stunden.', $this->mailText(4));

        $this->event('source_connected');
        $this->pass(3600);
        self::assertSame(5, $this->alerts(AlertSent::SOURCE_DOWN), 'Nach dem Verbinden endet die Erinnerung.');
        self::assertSame(1, $this->alerts(AlertSent::SOURCE_BACK));
    }

    public function testZeroSwitchesTheReminderOff(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.reminder_interval_minutes', 0, null);
        $this->event('source_disconnected');
        $this->pass(7200);

        self::assertSame(1, $this->alerts(AlertSent::SOURCE_DOWN));
        self::assertStringNotContainsString('Erinnerung', $this->mailText());
    }

    /** Ein neuer Ausfall kurz nach einem Alarm wartet auf den Abstand zwischen Alarmen und wird dann gemeldet. */
    public function testSecondOutageWithinTheRepeatIntervalIsReportedLater(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.reminder_interval_minutes', 0, null);
        $this->event('source_disconnected');
        $this->pass(60);
        $this->event('source_connected');
        $this->pass(60);
        $this->event('source_disconnected');
        $this->pass(600);
        self::assertSame(1, $this->alerts(AlertSent::SOURCE_DOWN), 'Der Abstand von 15 Minuten gilt auch für den zweiten Ausfall.');

        $this->pass(240);
        self::assertSame(2, $this->alerts(AlertSent::SOURCE_DOWN));
        self::assertStringContainsString('seit 16.12.2026 um 10:02 Uhr getrennt', $this->mailText(2));
    }

    /** Scheitert der Versand, etwa bei einem Ausfall des Mailservers, versucht es die Plattform später noch einmal. */
    public function testAlarmWithoutRecipientIsTriedAgain(): void
    {
        $this->station->setAlertEmails([]);
        $this->em()->flush();
        $this->event('source_disconnected');
        $this->pass(60);
        self::assertSame(0, $this->alerts(AlertSent::SOURCE_DOWN));

        $this->station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']) ?? self::fail('Sender fehlt');
        $this->station->setAlertEmails(['neu@example.org']);
        $this->em()->flush();
        $this->pass(900);
        self::assertSame(1, $this->alerts(AlertSent::SOURCE_DOWN));
        self::assertSame(['neu@example.org'], $this->recipientsOf(0));
    }

    /** Issue 182: Eine Meldung, die erst nach einem Ausfall der Steuerung ankommt, zählt ab ihrem eigenen Zeitpunkt. */
    public function testLateDisconnectAlarmsSoon(): void
    {
        $this->event('source_disconnected', 300);
        $this->runDueChecks();
        self::assertEmailCount(0, message: 'Kurz warten: Hinter der Trennung kann das neue Verbinden noch unterwegs sein.');

        $this->pass(10);
        self::assertEmailCount(1);
        self::assertStringContainsString('seit 16.12.2026 um 09:55 Uhr getrennt, also seit 5 Minuten.', $this->mailText());
    }

    public function testLateDisconnectWithReconnectSendsNoMail(): void
    {
        $this->event('source_disconnected', 300);
        $this->event('source_connected', 280);
        $this->pass(120);

        self::assertEmailCount(0);
    }

    /** Kommt das alte Verbinden erst nach der Trennung an, bleibt der Sender getrennt und bekommt keine Entwarnung. */
    public function testLateConnectBeforeTheOutageGivesNoAllClear(): void
    {
        $this->event('source_disconnected');
        $this->pass(60);
        self::assertSame(1, $this->alerts(AlertSent::SOURCE_DOWN));

        $this->event('source_connected', 90);
        self::assertSame(0, $this->alerts(AlertSent::SOURCE_BACK));
    }

    /** Ging nur die Antwort der Steuerung verloren, schickt der Encoder dieselbe Meldung noch einmal. */
    public function testRepeatedReportCountsOnce(): void
    {
        $this->event('source_disconnected');
        $this->event('source_disconnected');

        self::assertCount(1, $this->pending);
        self::assertSame(1, $this->em()->getRepository(SourceEvent::class)->count(['type' => SourceEvent::DISCONNECTED]));
    }

    /** Ein Titel, der nach der Trennung begann, läuft weiter, wenn deren Meldung erst danach ankommt. */
    public function testLateDisconnectKeepsTheNewerTitle(): void
    {
        $this->service(EventHandler::class)->handle('visador', 'metadata', $this->clock->now(), [['title', 'Neuer Titel']]);
        $this->event('source_disconnected', 60);

        $play = $this->em()->getRepository(TrackPlay::class)->findOneBy([]);
        self::assertInstanceOf(TrackPlay::class, $play);
        self::assertNull($play->endedAt());
    }

    public function testRecoveryMailOnlyAfterAlarm(): void
    {
        $this->event('source_connected');
        self::assertEmailCount(0);

        $this->event('source_disconnected');
        $this->clock->sleep(65);
        $this->runDueChecks();
        $this->clock->sleep(60);
        $this->event('source_connected');

        self::assertEmailCount(2);
        self::assertStringContainsString('Entwarnung für Visador Radio: Die Zuspielung läuft seit 16.12.2026 um 10:02 Uhr wieder.', $this->mailText(1));
    }

    public function testFallsBackToStationAdminsWithoutAlertEmails(): void
    {
        $this->station->setAlertEmails([]);
        $admin = $this->createUser('chefin@example.org', false);
        $team = $this->createUser('team@example.org', false);
        $this->addMember($admin, $this->station, Membership::ROLE_STATION_ADMIN);
        $this->addMember($team, $this->station, Membership::ROLE_STATION_TEAM);

        $this->event('source_disconnected');
        $this->clock->sleep(60);
        $this->runDueChecks();

        self::assertEmailCount(1);
        self::assertSame(['chefin@example.org'], $this->recipientsOf(0));
    }

    public function testDelayFollowsSetting(): void
    {
        $this->service(SettingsRegistry::class)->set('alerts.source_down_after_seconds', 120, null);
        $this->event('source_disconnected');

        self::assertCount(1, $this->pending);
        self::assertSame($this->clock->now()->getTimestamp() + 120, $this->pending[0][1]);

        $this->clock->sleep(60);
        $this->runDueChecks();
        self::assertEmailCount(0);
    }

    public function testTestMailOfPullStationNamesTheStream(): void
    {
        $this->station->configureSource(Station::SOURCE_PULL, Station::PROTOCOL_ICECAST, 'https://stream.example.org/live.mp3');
        $this->em()->flush();
        $this->login($this->createUser());
        $this->json('POST', '/api/stations/visador/alerts/test');
        $this->assertStatus(202);

        $mail = $this->mailText();
        self::assertStringContainsString('Diese Adresse bekommt eine Mail, wenn die Plattform den Stream der Quelle länger nicht erreicht oder dort nur Stille kommt, und eine Entwarnung, sobald er zurück ist.', $mail);
        self::assertStringNotContainsString('Sendeprogramm', $mail);
    }

    public function testTestMailEndpointAnnouncesMailWithSpamHint(): void
    {
        $this->login($this->createUser());
        $body = $this->json('POST', '/api/stations/visador/alerts/test');
        $this->assertStatus(202);
        self::assertStringContainsString('alarm@example.org', $body['message']);
        self::assertStringEndsWith(SpamFolderNotice::TEXT, $body['message']);
        self::assertStringContainsString('Testalarm für Visador Radio', $this->mailText());
        self::assertStringContainsString('wenn die Zuspielung vom Sendeprogramm länger getrennt bleibt oder nur Stille sendet, und eine Entwarnung, sobald sie zurück ist.', $this->mailText());

        $this->station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']) ?? self::fail('Sender fehlt');
        $this->station->setAlertEmails([]);
        $this->em()->flush();
        $body = $this->json('POST', '/api/stations/visador/alerts/test');
        $this->assertStatus(422);
        self::assertStringContainsString('Kontakte für Alarme', $body['error']['message']);
    }
}
