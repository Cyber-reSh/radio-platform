<?php

declare(strict_types=1);

namespace App\Tests\Alerts;

use App\Accounts\Domain\Membership;
use App\Alerts\Domain\AlertSent;
use App\Alerts\Infrastructure\CheckSourceDownHandler;
use App\Alerts\Infrastructure\CheckSourceDownMessage;
use App\Encoder\Application\EventHandler;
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

    private function event(string $type): void
    {
        $this->service(EventHandler::class)->handle('visador', $type, $this->clock->now(), []);
    }

    /** Spielt die verzögerten Prüfungen ab, die bis jetzt fällig sind, so wie der Worker es täte. */
    private function runDueChecks(): void
    {
        $transport = $this->transport();
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if (!$message instanceof CheckSourceDownMessage) {
                continue;
            }
            $delay = $envelope->last(DelayStamp::class)?->getDelay() ?? 0;
            if (new \DateTimeImmutable($message->disconnectedAt)->getTimestamp() + intdiv($delay, 1000) <= $this->clock->now()->getTimestamp()) {
                $this->service(CheckSourceDownHandler::class)($message);
                $transport->ack($envelope);
            }
        }
        $transport->reset();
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

        $sent = $this->transport()->getSent();
        self::assertCount(1, $sent);
        self::assertSame(120000, $sent[0]->last(DelayStamp::class)?->getDelay());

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
