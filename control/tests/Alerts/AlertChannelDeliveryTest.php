<?php

declare(strict_types=1);

namespace App\Tests\Alerts;

use App\Alerts\Application\SourceDownCheck;
use App\Alerts\Domain\AlertChannel;
use App\Alerts\Domain\AlertSent;
use App\Alerts\Infrastructure\SendChannelAlertMessage;
use App\Encoder\Domain\SourceEvent;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Infrastructure\Crypto;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeAlertHttpClient;
use App\Tests\Support\FakeDnsResolver;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** Ausfall, Entwarnung und Wiederholung über die Kanäle, neben der Mail und ohne sie. */
final class AlertChannelDeliveryTest extends ApiTestCase
{
    private MockClock $clock;
    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        FakeAlertHttpClient::forget();
        FakeDnsResolver::reset();
        FakeDnsResolver::address('ntfy.sh', ['198.51.100.7']);
        FakeDnsResolver::address('hooks.example.org', ['198.51.100.9']);
        $this->clock = new MockClock('2026-12-24 03:00:00', 'Europe/Berlin');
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

    private function channel(string $topic): AlertChannel
    {
        $config = json_encode(['server' => 'https://ntfy.sh', 'topic' => $topic], \JSON_THROW_ON_ERROR);
        $channel = new AlertChannel($this->station, 'ntfy', null, $this->service(Crypto::class)->encrypt($config), $this->clock->now());
        $this->em()->persist($channel);
        $this->em()->flush();

        return $channel;
    }

    private function event(string $type): void
    {
        $this->em()->persist(new SourceEvent($this->station, $type, $this->clock->now(), []));
        $this->em()->flush();
    }

    private function sourceDown(): ?int
    {
        $this->event(SourceEvent::DISCONNECTED);
        $at = $this->clock->now();
        $this->clock->sleep(60);

        return $this->service(SourceDownCheck::class)->check($this->station, $at);
    }

    /** @return list<string> */
    private function topics(): array
    {
        return array_map(static fn (int $i): string => (string) FakeAlertHttpClient::body($i)['topic'], array_keys(FakeAlertHttpClient::$requests));
    }

    private function sent(string $kind): int
    {
        return $this->em()->getRepository(AlertSent::class)->count(['kind' => $kind]);
    }

    /** @return list<SendChannelAlertMessage> bisher eingereihte Aufträge */
    private function queued(): array
    {
        return array_values(array_filter(array_map(static fn (Envelope $e): object => $e->getMessage(), $this->transport()->getSent()), static fn (object $m): bool => $m instanceof SendChannelAlertMessage));
    }

    /** @return list<int> Wartezeiten der Wiederholungen in Sekunden */
    private function retryDelays(): array
    {
        $delays = [];
        foreach ($this->transport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof SendChannelAlertMessage && $message->attempt > 1) {
                $delays[] = intdiv($envelope->last(DelayStamp::class)?->getDelay() ?? 0, 1000);
            }
        }

        return $delays;
    }

    private function transport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    public function testOutageAndAllClearReachEveryActiveChannel(): void
    {
        $this->channel('eins');
        $this->channel('zwei');
        $this->channel('aus')->setEnabled(false);
        $this->em()->flush();

        $this->sourceDown();
        self::assertSame([], FakeAlertHttpClient::$requests, 'Der Versand läuft über die Warteschlange und hält den Encoder nicht auf.');
        $this->runQueue();
        self::assertEmailCount(1);
        self::assertSame(['eins', 'zwei'], $this->topics());
        self::assertStringContainsString('getrennt', (string) FakeAlertHttpClient::body()['title']);
        self::assertStringContainsString('Stille', (string) FakeAlertHttpClient::body()['message']);
        self::assertSame(1, $this->sent(AlertSent::SOURCE_DOWN), 'Mail und Kanäle sind ein Alarm.');

        $this->clock->sleep(120);
        $this->event(SourceEvent::CONNECTED);
        self::assertTrue($this->service(SourceDownCheck::class)->recovered($this->station, $this->clock->now()));
        $this->runQueue();
        self::assertSame(['eins', 'zwei', 'eins', 'zwei'], $this->topics());
        self::assertStringContainsString('läuft wieder', (string) FakeAlertHttpClient::body(2)['title']);
    }

    public function testOneBrokenChannelDoesNotStopTheOthersAndIsRetried(): void
    {
        $broken = $this->channel('kaputt');
        $this->channel('gut');
        $this->service(SettingsRegistry::class)->set('alerts.channel_retry_seconds', 30, null);
        FakeAlertHttpClient::answer(new MockResponse('', ['http_code' => 500]));

        $this->sourceDown();
        $this->runQueue();
        self::assertSame(['kaputt', 'gut'], $this->topics());
        $this->em()->refresh($broken);
        self::assertStringContainsString('HTTP 500', (string) $broken->lastError());
        self::assertSame([30], $this->retryDelays());

        $this->clock->sleep(31);
        $this->runQueue();
        self::assertSame(['kaputt', 'gut', 'kaputt'], $this->topics());
        $this->em()->refresh($broken);
        self::assertNull($broken->lastError());
        self::assertSame([30], $this->retryDelays());
    }

    public function testRetriesEndAfterTheConfiguredNumber(): void
    {
        $this->channel('kaputt');
        $this->service(SettingsRegistry::class)->set('alerts.channel_retries', 1, null);
        FakeAlertHttpClient::answer(...array_map(static fn (): MockResponse => new MockResponse('', ['http_code' => 500]), range(1, 3)));

        $this->sourceDown();
        $this->runQueue();
        $this->clock->sleep(61);
        $this->runQueue();
        self::assertSame([60], $this->retryDelays());
        self::assertCount(2, FakeAlertHttpClient::$requests);
    }

    public function testRetryIsDroppedOnceTheAllClearWentOut(): void
    {
        $this->channel('kaputt');
        FakeAlertHttpClient::answer(new MockResponse('', ['http_code' => 500]));
        $this->sourceDown();
        $this->runQueue();

        $this->clock->sleep(20);
        $this->event(SourceEvent::CONNECTED);
        $this->service(SourceDownCheck::class)->recovered($this->station, $this->clock->now());
        $this->runQueue();
        $this->clock->sleep(61);
        self::assertSame(1, $this->runQueue(), 'Die Wiederholung ist fällig.');

        self::assertCount(2, FakeAlertHttpClient::$requests, 'Nach der Entwarnung käme der alte Alarm verkehrt herum an.');
        self::assertStringContainsString('läuft wieder', (string) FakeAlertHttpClient::body(1)['title']);
    }

    /** Ohne Alarm-Kontakt und Sender-Admin gibt es keine Mail; der Kanal trägt den Alarm allein. */
    public function testChannelAloneCountsAsAlarmOnceItArrived(): void
    {
        $this->station->setAlertEmails([]);
        $this->channel('eins');

        self::assertSame(900, $this->sourceDown(), 'Solange nichts ankam, bleibt der Alarm offen.');
        self::assertSame(0, $this->sent(AlertSent::SOURCE_DOWN));
        $this->runQueue();
        self::assertEmailCount(0);
        self::assertSame(1, $this->sent(AlertSent::SOURCE_DOWN));

        $this->event(SourceEvent::CONNECTED);
        $this->service(SourceDownCheck::class)->recovered($this->station, $this->clock->now());
        $this->runQueue();
        self::assertStringContainsString('läuft wieder', (string) FakeAlertHttpClient::body(1)['title']);
    }

    /** Der Leitstand meldet eine nicht startende Fassung bei jeder Abfrage; ohne Mail darf das keine Flut auslösen. */
    public function testUndeliveredAlarmIsQueuedOncePerInterval(): void
    {
        $this->station->setAlertEmails([]);
        $this->channel('kaputt');
        $alerts = $this->service(SourceDownCheck::class);
        for ($i = 0; $i < 5; ++$i) {
            $alerts->encoderFallback($this->station, 'Bitrate 100');
            $this->clock->sleep(10);
        }
        self::assertCount(1, $this->queued());

        $this->clock->sleep(900);
        $alerts->encoderFallback($this->station, 'Bitrate 100');
        self::assertCount(2, $this->queued());
    }

    public function testEveryKindOfAlarmHasAShortText(): void
    {
        $this->channel('eins');
        $alerts = $this->service(SourceDownCheck::class);
        $alerts->encoderFallback($this->station, 'Bitrate 100');
        $alerts->encoderFallback($this->station, null);
        $alerts->hostsMissing($this->station, [['name' => 'listen.example.org', 'reason' => 'CNAME fehlt']], false);
        $alerts->hostsMissing($this->station, [['name' => 'listen.example.org', 'reason' => 'CNAME fehlt']], true);
        $this->event(SourceEvent::CONNECTED);
        $this->em()->persist(new SourceEvent($this->station, SourceEvent::SILENCE_STARTED, $this->clock->now(), ['seconds' => '30']));
        $this->em()->flush();
        $alerts->checkSilence($this->station, $this->clock->now());
        for ($i = 0; $i < 12; ++$i) {
            $this->event(SourceEvent::REJECTED);
        }
        $alerts->rejectedLogins($this->station, $this->clock->now());
        $this->runQueue();

        $texts = array_map(static fn (int $i): string => (string) FakeAlertHttpClient::body($i)['message'], array_keys(FakeAlertHttpClient::$requests));
        self::assertCount(6, $texts);
        foreach (['Bitrate 100', 'aktuellen Einstellungen', 'listen.example.org', 'nicht mehr erreichbar', 'Stille', '12 abgelehnte Anmeldungen'] as $i => $expected) {
            self::assertStringContainsString($expected, $texts[$i]);
        }
        $clean = array_filter($texts, static fn (string $text): bool => $text !== trim($text) || str_contains($text, '  '));
        self::assertSame([], $clean, 'Texte ohne Leerzeilen am Rand und doppelte Leerzeichen');
    }
}
