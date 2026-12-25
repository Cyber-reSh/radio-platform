<?php

declare(strict_types=1);

namespace App\Tests\Live;

use App\Accounts\Domain\Membership;
use App\Alerts\Domain\AlertSent;
use App\Encoder\Domain\SourceEvent;
use App\Live\Application\LiveSnapshot;
use App\Live\Application\StationHealth;
use App\Player\Domain\CoverArt;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class OverviewTest extends LiveTestCase
{
    private const AGENT_RUNNING = '[{"station":"visador","hash":"x","state":"running","restarts":0,"last_exit":null}]';

    protected function setUp(): void
    {
        parent::setUp();
        // Der Leitstand rechnet mit der echten Uhr; die Abfrage soll also gerade eben gelaufen sein.
        $this->clock = new MockClock();
    }

    public function testNeedsLogin(): void
    {
        $this->json('GET', '/api/overview');
        $this->assertStatus(401);
    }

    public function testRunningStationIsOkAndCountsListeners(): void
    {
        $station = $this->createStation('visador');
        $this->connectSource($station);
        $this->poller([$this->icecastFixture()], [self::AGENT_RUNNING])->poll();
        $this->login($this->createUser());

        $body = $this->json('GET', '/api/overview');
        $this->assertStatus(200);
        $entry = $body['stations'][0];
        self::assertSame('visador', $entry['slug']);
        self::assertSame('ok', $entry['state']);
        self::assertSame([], $entry['problems']);
        self::assertFalse($entry['stale']);
        self::assertSame(10, $entry['listeners_total']);
        self::assertTrue($entry['source_connected']);
        self::assertNull($entry['last_alert']);
        self::assertSame(['stations' => 1, 'enabled' => 1, 'disturbed' => 0, 'listeners' => 10], $body['totals']);
        self::assertSame(10, $body['refresh_seconds']);
        self::assertSame(30, $body['stale_after_seconds']);
    }

    /** Leitstand und Reiter „Live“ zeigen das Cover auch dann, wenn kein Player offen ist. */
    public function testRunningTitleComesWithItsCover(): void
    {
        $station = $this->createStation('visador');
        $this->connectSource($station);
        $this->playTitles($station, [['09:00', 'Unheilig - Wunderschön'], ['09:04', 'Santiano - Frei wie der Wind']]);
        $this->login($this->createUser());

        $this->poller([$this->icecastFixture()], [self::AGENT_RUNNING])->poll();
        $entry = $this->json('GET', '/api/overview')['stations'][0];
        self::assertSame('Santiano - Frei wie der Wind', $entry['current_title']);
        self::assertNull($entry['current_cover_url']);

        $this->em()->persist(new CoverArt(sha1('santiano|frei wie der wind'), 'https://is1.example/b/600x600bb.jpg', 'itunes-DE', new \DateTimeImmutable()));
        $this->em()->flush();
        $this->poller([$this->icecastFixture()], [self::AGENT_RUNNING])->poll();
        self::assertSame('https://is1.example/b/600x600bb.jpg', $this->json('GET', '/api/overview')['stations'][0]['current_cover_url']);
        self::assertSame('https://is1.example/b/600x600bb.jpg', $this->json('GET', '/api/stations/visador/live')['live']['current_cover_url']);
    }

    /** Die Zustandsdatei liegt am Ort aus BACKUP_STATUS_FILE (.env.test); den Inhalt schreibt sonst der Dienst „backup“. */
    public function testOperatorsSeeTheStateOfTheRemoteBackup(): void
    {
        $file = str_replace('%kernel.project_dir%', \dirname(__DIR__, 2), (string) $_SERVER['BACKUP_STATUS_FILE']);
        (new Filesystem())->dumpFile($file, (string) json_encode(['state' => 'ok', 'last_success_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'size_bytes' => 2048]));
        try {
            $this->login($this->createUser());
            $backup = $this->json('GET', '/api/overview')['backup'];
            self::assertSame(['ok', 'aktuell'], [$backup['state'], $backup['label']]);
            self::assertStringContainsString('2,0 KB', $backup['message']);

            $this->login($this->createUser('sender@example.org', false));
            self::assertNull($this->json('GET', '/api/overview')['backup'], 'Den Stand des Servers sehen nur Betreiber.');
        } finally {
            unlink($file);
        }
    }

    public function testOperatorsSeeAStalledRecording(): void
    {
        $station = $this->createStation('visador');
        $this->login($this->createUser());
        $without = $this->json('GET', '/api/overview');
        self::assertNull($without['recording'], 'Ohne Mitschnitt gibt es nichts zu melden.');

        $station = $this->em()->find(Station::class, $station->id()) ?? self::fail('Sender fehlt.');
        $station->configureRecording(true, null, null);
        // Eingeschaltet vor zwei Tagen, und noch immer ist kein Ton angekommen.
        $station->touch(new \DateTimeImmutable('-2 days'));
        $this->em()->flush();
        $stalled = $this->json('GET', '/api/overview');
        self::assertSame('error', $stalled['recording']['state']);
        self::assertStringContainsString($station->name(), $stalled['recording']['message']);

        $this->login($this->createUser('sender@example.org', false));
        $member = $this->json('GET', '/api/overview');
        self::assertNull($member['recording'], 'Den Stand des Servers sehen nur Betreiber.');
    }

    public function testDisconnectedSourceAndStoppedEncoderAreADisturbanceWithLastAlert(): void
    {
        $station = $this->createStation('visador');
        $this->connectSource($station, false);
        $this->poller([$this->icecastFixture()], ['[]'])->poll();
        $this->em()->persist(new AlertSent($station, AlertSent::SOURCE_DOWN, new \DateTimeImmutable('2026-12-16 07:12:00+01:00'), ['alarm@example.org']));
        $this->em()->flush();
        $this->login($this->createUser());

        $body = $this->json('GET', '/api/overview');
        $entry = $body['stations'][0];
        self::assertSame('error', $entry['state']);
        self::assertSame(['Zuspielung getrennt', 'Encoder gestoppt'], $entry['problems']);
        self::assertSame('source_down', $entry['last_alert']['kind']);
        self::assertEquals(new \DateTimeImmutable('2026-12-16T07:12:00+01:00'), new \DateTimeImmutable($entry['last_alert']['sent_at']));
        self::assertSame(1, $body['totals']['disturbed']);
    }

    public function testSilentSourceIsADisturbance(): void
    {
        $station = $this->createStation('visador');
        $this->connectSource($station);
        $this->em()->persist(new SourceEvent($station, SourceEvent::SILENCE_STARTED, $this->clock->now(), ['seconds' => '30']));
        $this->em()->flush();
        $this->poller([$this->icecastFixture()], [self::AGENT_RUNNING])->poll();
        $this->login($this->createUser());

        $entry = $this->json('GET', '/api/overview')['stations'][0];
        self::assertSame('error', $entry['state']);
        self::assertSame(['Zuspielung sendet nur Stille'], $entry['problems']);
    }

    /** Issue 176: Mit der Reservequelle hören die Hörer ein Programm; der Sender braucht trotzdem Aufmerksamkeit. */
    public function testReserveOnAirIsAHintAndTheStreamCountsAsRunning(): void
    {
        $station = $this->createStation('visador');
        $station->configureReserve(Station::RESERVE_PULL, 'https://example.org/reserve.mp3');
        $this->connectSource($station, false);
        foreach ([[SourceEvent::RESERVE_CONNECTED, []], [SourceEvent::RESERVE_SILENCE_ENDED, []], [SourceEvent::ON_AIR, ['source' => 'reserve']]] as [$type, $data]) {
            $this->em()->persist(new SourceEvent($station, $type, $this->clock->now(), $data));
        }
        $this->em()->flush();
        $this->poller([$this->icecastFixture()], [self::AGENT_RUNNING])->poll();
        $this->login($this->createUser());

        $body = $this->json('GET', '/api/overview');
        self::assertSame('warn', $body['stations'][0]['state']);
        self::assertSame(['Reservequelle auf Sendung, Zuspielung getrennt'], $body['stations'][0]['problems']);
        self::assertSame('reserve', $body['stations'][0]['on_air']);
        self::assertSame(0, $body['totals']['disturbed']);

        $live = $this->json('GET', '/api/stations/visador/live')['live'];
        self::assertSame(['reserve', 'ready', false], [$live['on_air'], $live['reserve_state'], $live['source_connected']]);

        $this->client->request('GET', '/status/visador/shoutcast-7');
        self::assertStringStartsWith('<html><body>10,1,', (string) $this->client->getResponse()->getContent());
    }

    public function testStaleSnapshotFollowsTheSetting(): void
    {
        $station = $this->createStation('visador');
        $this->connectSource($station);
        $this->clock->modify('-120 seconds');
        $this->poller([$this->icecastFixture()], [self::AGENT_RUNNING])->poll();
        $this->login($this->createUser());

        $entry = $this->json('GET', '/api/overview')['stations'][0];
        self::assertSame('warn', $entry['state']);
        self::assertSame(['Live-Daten veraltet'], $entry['problems']);
        self::assertTrue($entry['stale']);

        $this->settings()->set('live.stale_after_seconds', 300, null);
        $body = $this->json('GET', '/api/overview');
        self::assertSame('ok', $body['stations'][0]['state']);
        self::assertSame(300, $body['stale_after_seconds']);
    }

    public function testDisabledStationIsOffAndNotCounted(): void
    {
        $station = $this->createStation('visador');
        $station->setEnabled(false);
        $this->em()->flush();
        $this->poller([$this->icecastFixture()], ['[]'])->poll();
        $this->login($this->createUser());

        $body = $this->json('GET', '/api/overview');
        self::assertSame('off', $body['stations'][0]['state']);
        self::assertSame(['stations' => 1, 'enabled' => 0, 'disturbed' => 0, 'listeners' => 0], $body['totals']);
    }

    public function testStationWithoutSnapshotWaitsForLiveData(): void
    {
        $this->createStation('visador');
        $this->login($this->createUser());

        $entry = $this->json('GET', '/api/overview')['stations'][0];
        self::assertSame('warn', $entry['state']);
        self::assertSame(['Noch keine Live-Daten'], $entry['problems']);
        self::assertNull($entry['listeners_total']);
    }

    public function testMemberSeesOnlyOwnStations(): void
    {
        $own = $this->createStation('visador', 'Visador Radio');
        $this->createStation('luebeck', 'Radio Lübeck');
        $member = $this->createUser('team@example.org', false);
        $this->addMember($member, $own, Membership::ROLE_STATION_ADMIN);
        $this->login($member);

        $body = $this->json('GET', '/api/overview');
        self::assertSame(['visador'], array_column($body['stations'], 'slug'));
        self::assertSame(1, $body['totals']['stations']);
    }

    public function testHealthReportsRestartUnknownEncoderAndFormatMismatchAsHints(): void
    {
        $station = $this->createStation('visador');
        $now = new \DateTimeImmutable('2026-12-16 10:00:00');
        $snapshot = static fn (string $encoder, bool $mismatch): LiveSnapshot => new LiveSnapshot([], 0, 0, '2026-12-16', true, null, null, $mismatch, $encoder, 0, $now);

        self::assertSame(['state' => 'warn', 'problems' => ['Encoder startet neu'], 'stale' => false], $this->health()->assess($station, $snapshot('restarting', false), $now));
        self::assertSame(['state' => 'warn', 'problems' => ['Zustand des Encoders unbekannt', 'Zuspielung kommt in einem anderen Format'], 'stale' => false], $this->health()->assess($station, $snapshot('unknown', true), $now));

        // Ein Stand, den noch die vorige Version gespeichert hat, nennt nicht, was auf Sendung ist.
        $old = $snapshot('running', false)->toArray();
        unset($old['on_air'], $old['reserve_state']);
        self::assertSame('main', LiveSnapshot::fromArray($old)->onAir);
        self::assertSame('fallback', LiveSnapshot::fromArray(['source_silent' => true] + $old)->onAir);
        self::assertSame('ok', $this->health()->assess($station, LiveSnapshot::fromArray($old), $now)['state']);

        $never = new LiveSnapshot([], 0, 0, '2026-12-16', true, null, null, false, 'running', 0, null);
        self::assertSame(['state' => 'warn', 'problems' => ['Icecast hat noch nicht geantwortet'], 'stale' => true], $this->health()->assess($station, $never, $now));
    }

    private function health(): StationHealth
    {
        /** @var StationHealth $health */
        $health = $this->service(StationHealth::class);

        return $health;
    }

    private function settings(): SettingsRegistry
    {
        /** @var SettingsRegistry $settings */
        $settings = $this->service(SettingsRegistry::class);

        return $settings;
    }
}
