<?php

declare(strict_types=1);

namespace App\Tests\Live;

use App\Edges\Application\EdgeReports;
use App\Encoder\Domain\SourceEvent;
use App\Live\Application\StationHealth;
use App\Recordings\Application\RecorderReport;
use App\Recordings\Application\RecorderStatus;
use App\Recordings\Application\StationRecordingReport;
use App\Settings\Application\SettingsRegistry;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;

final class LivePollerTest extends LiveTestCase
{
    public function testPollerStoresListenersPerStreamAndTotal(): void
    {
        $visador = $this->createStation('visador');
        $this->createStation('wismar', 'wismar.fm');
        $this->connectSource($visador);
        $this->playTitles($visador, [['09:58:00', 'Mötley Crüe - Dr. Feelgood']]);

        $this->poller([$this->icecastFixture()], ['[{"station":"visador","hash":"x","state":"running","restarts":2,"last_exit":null}]'])->poll();

        $live = $this->poller([])->snapshot('visador');
        self::assertNotNull($live);
        self::assertSame(7, $live->listeners['mp3']);
        self::assertSame(3, $live->listeners['aac-high']);
        self::assertSame(0, $live->listeners['aac-low']);
        self::assertSame(10, $live->listenersTotal);
        self::assertTrue($live->sourceConnected);
        self::assertSame('Mötley Crüe - Dr. Feelgood', $live->currentTitle);
        self::assertSame('running', $live->encoderState);
        self::assertSame(2, $live->encoderRestarts);
        self::assertEquals($this->clock->now(), $live->updatedAt);

        $wismar = $this->poller([])->snapshot('wismar');
        self::assertSame(11, $wismar?->listenersTotal);
        self::assertSame('stopped', $wismar->encoderState, 'Ein Sender, den der Agent nicht kennt, gilt als gestoppt.');
        self::assertFalse($wismar->sourceConnected);
    }

    /**
     * Hörer an Edge-Servern zählen zu ihrem Stream. Am Origin zählt Icecast jeden Edge-Server, der einen Stream
     * abholt, als Hörer; diese Abrufe gehören nicht in die Zahl.
     */
    public function testListenersAtEdgeServersCountForTheirStream(): void
    {
        $this->createStation('visador');
        Clock::set($this->clock);
        try {
            $report = fn (array $nodes) => $this->service(EdgeReports::class)->store([
                'sent_at' => $this->clock->now()->getTimestamp(),
                'nodes' => array_map(static fn (string $hostname, ?array $mounts): array => [
                    'hostname' => $hostname, 'group' => 'nord', 'state' => 'active', 'since' => null, 'addresses' => [],
                    'tx_bps' => 1_000_000, 'rx_bps' => 1_000, 'listeners' => array_sum($mounts ?? []), 'message' => null,
                ] + ($mounts === null ? [] : ['mounts' => $mounts]), array_keys($nodes), $nodes),
                'groups' => [],
                'problems' => [],
            ]);
            // Am Origin laut Icecast: mp3 7, aac-high 3, aac-low 0. Zwei Edge-Server holen mp3 ab, einer aac-high.
            $report(['edge-nord-a1' => ['/visador/mp3' => 40, '/visador/aac-high' => 6], 'edge-nord-b2' => ['/visador/mp3' => 5]]);
            $this->poller([$this->icecastFixture()])->poll();
            $live = $this->poller([])->snapshot('visador');
            self::assertNotNull($live);
            self::assertEquals(['mp3' => 7 - 2 + 45, 'aac-high' => 3 - 1 + 6, 'aac-low' => 0], array_intersect_key($live->listeners, ['mp3' => 1, 'aac-high' => 1, 'aac-low' => 1]));
            self::assertSame(58, $live->listenersTotal);
            self::assertSame(58, $live->peakToday);

            // Mehr Abrufe als Hörer am Origin gibt es nicht; unter null geht es nicht.
            $report(['edge-nord-a1' => ['/visador/aac-low' => 4], 'edge-nord-b2' => ['/visador/aac-low' => 0]]);
            $this->poller([$this->icecastFixture()])->poll();
            self::assertSame(4, $this->poller([])->snapshot('visador')?->listeners['aac-low']);

            // Meldet eas länger nichts, zählt wieder allein der Origin.
            $this->clock->sleep(91);
            $this->poller([$this->icecastFixture()])->poll();
            $live = $this->poller([])->snapshot('visador');
            self::assertEquals(['mp3' => 7, 'aac-high' => 3], array_intersect_key($live->listeners, ['mp3' => 1, 'aac-high' => 1]));
            self::assertSame(58, $live->peakToday, 'Der Höchstwert des Tages bleibt.');
        } finally {
            Clock::set(new NativeClock());
        }
    }

    /** Der Mitschnitt holt den Stream wie ein Hörer ab; in den Hörerzahlen hat er nichts zu suchen. */
    public function testOwnRecordingIsNoListener(): void
    {
        $visador = $this->createStation('visador');
        $file = sys_get_temp_dir().'/recorder-status-'.bin2hex(random_bytes(6)).'.json';
        $status = new RecorderStatus($file, $this->service(SettingsRegistry::class));
        $report = fn (string $mount): RecorderReport => new RecorderReport($this->clock->now(), false, null, [
            $visador->id()->toRfc4122() => new StationRecordingReport(StationRecordingReport::RECORDING, 'x', $mount, $this->clock->now()),
        ]);
        try {
            $status->write($report('/visador/mp3'));
            $this->poller([$this->icecastFixture()], recorder: $status)->poll();
            $live = $this->poller([])->snapshot('visador');
            self::assertEquals(['mp3' => 6, 'aac-high' => 3], array_intersect_key($live->listeners ?? [], ['mp3' => 1, 'aac-high' => 1]));

            $status->write($report('/visador/aac-low'));
            $this->poller([$this->icecastFixture()], recorder: $status)->poll();
            self::assertSame(0, $this->poller([])->snapshot('visador')?->listeners['aac-low'], 'Unter null geht es nicht.');

            $this->clock->sleep(3600);
            $status->write(new RecorderReport($this->clock->now()->modify('-1 hour'), false, null, $report('/visador/mp3')->stations));
            $this->poller([$this->icecastFixture()], recorder: $status)->poll();
            self::assertSame(7, $this->poller([])->snapshot('visador')?->listeners['mp3'], 'Ein stehengebliebener Dienst hört nicht mehr zu.');
        } finally {
            @unlink($file);
        }
    }

    /** Verbunden und stumm ist ein eigener Zustand; getrennt zählt die letzte Meldung über Stille nicht. */
    public function testSilentSourceIsReportedWhileConnected(): void
    {
        $visador = $this->createStation('visador');
        $silent = function (string $type) use ($visador): bool {
            $this->clock->sleep(1);
            $this->em()->persist(new SourceEvent($visador, $type, $this->clock->now(), []));
            $this->em()->flush();
            $this->poller([$this->icecastFixture()])->poll();
            $live = $this->poller([])->snapshot('visador');
            self::assertNotNull($live);
            self::assertSame($live->sourceSilent, $live->toArray()['source_silent']);

            return $live->sourceSilent;
        };

        self::assertFalse($silent(SourceEvent::CONNECTED));
        self::assertTrue($silent(SourceEvent::SILENCE_STARTED));
        self::assertTrue($silent(SourceEvent::METADATA), 'Titel laufen auch bei Stille weiter.');
        self::assertFalse($silent(SourceEvent::DISCONNECTED));
        self::assertTrue($silent(SourceEvent::CONNECTED), 'Bis zum ersten Ton bleibt es still.');
        self::assertFalse($silent(SourceEvent::SILENCE_ENDED));
    }

    /**
     * Issue 216: Startet der Encoder mit den neuen Einstellungen nicht, läuft die vorherige Fassung. Leitstand und Mail
     * nennen den Grund; die Entwarnung folgt erst, wenn die aktuellen Einstellungen sich bewährt haben.
     */
    public function testFallbackToTheProvenScriptIsShownAndReportedOnce(): void
    {
        $visador = $this->createStation('visador');
        $visador->setAlertEmails(['alarm@example.org']);
        $this->em()->flush();
        $poll = function (string $extra): ?string {
            $this->clock->sleep(10);
            $this->poller([$this->icecastFixture()], ['[{"station":"visador","hash":"x","state":"running","restarts":2,"last_exit":null'.$extra.'}]'])->poll();
            $live = $this->poller([])->snapshot('visador');
            self::assertNotNull($live);
            self::assertSame($live->encoderFallback, $live->toArray()['encoder_fallback']);

            return $live->encoderFallback;
        };

        self::assertNull($poll(''), 'Ein älterer Agent meldet das Feld noch nicht.');
        self::assertEmailCount(0);

        $reason = 'beendet mit Exit-Code 1';
        self::assertSame($reason, $poll(',"fallback":"'.$reason.'","proven":false'));
        self::assertSame($reason, $poll(',"fallback":"'.$reason.'","proven":false'));
        self::assertEmailCount(1);
        self::assertStringContainsString('bei Visador Radio startet der Encoder mit den zuletzt geänderten Einstellungen nicht (beendet mit Exit-Code 1). Der Sender läuft deshalb mit der vorherigen Fassung weiter', $this->mailText());
        $health = $this->service(StationHealth::class)->assess($visador, $this->poller([])->snapshot('visador'), $this->clock->now());
        self::assertContains('Letzte Änderung läuft nicht, vorherige Fassung auf Sendung', $health['problems']);

        self::assertNull($poll(',"fallback":null,"proven":false'));
        self::assertEmailCount(1, message: 'Die neue Fassung ist noch in der Probe.');
        self::assertNull($poll(',"fallback":null,"proven":true'));
        self::assertNull($poll(',"fallback":null,"proven":true'));
        self::assertEmailCount(2);
        self::assertStringContainsString('Entwarnung für Visador Radio: Der Encoder läuft wieder mit den aktuellen Einstellungen.', $this->mailText(1));
    }

    /** Störungen im Datenstrom der Quelle zählen für das Fenster aus den Einstellungen (Issue 3). */
    public function testStreamErrorsOfTheWindowAreCounted(): void
    {
        $visador = $this->createStation('visador');
        $now = $this->clock->now();
        foreach ([[90_000, 'alt'], [7_200, 'ffmpeg'], [60, 'ffmpeg']] as [$secondsAgo, $kind]) {
            $this->em()->persist(new SourceEvent($visador, SourceEvent::STREAM_ERROR, $now->modify('-'.$secondsAgo.' seconds'), ['kind' => $kind, 'message' => 'Fehler '.$kind]));
        }
        $this->em()->flush();

        $this->poller([$this->icecastFixture()])->poll();
        $live = $this->poller([])->snapshot('visador');
        self::assertSame(2, $live?->streamErrors, 'Vorgabe: die letzten 24 Stunden.');
        self::assertSame(24, $live->streamErrorHours);
        self::assertEquals($now->modify('-60 seconds'), $live->lastStreamErrorAt);
        self::assertSame(2, $live->toArray()['stream_errors']);
        self::assertEquals($now->modify('-60 seconds'), new \DateTimeImmutable((string) $live->toArray()['last_stream_error_at']));

        $this->service(SettingsRegistry::class)->set('live.stream_error_window_hours', 1, null);
        $this->poller([$this->icecastFixture()])->poll();
        $live = $this->poller([])->snapshot('visador');
        self::assertSame(1, $live?->streamErrors);
        self::assertSame(1, $live->streamErrorHours);

        $this->createStation('wismar', 'wismar.fm');
        $this->poller([$this->icecastFixture()])->poll();
        $wismar = $this->poller([])->snapshot('wismar');
        self::assertSame(0, $wismar?->streamErrors);
        self::assertNull($wismar->lastStreamErrorAt);
    }

    /** Abgelehnte Anmeldungen der Zuspielung stehen mit Anzahl, Zeitpunkt und Adresse in den Live-Daten (Issue 59). */
    public function testRejectedLoginsOfTheWindowAreCounted(): void
    {
        $visador = $this->createStation('visador');
        $now = $this->clock->now();
        foreach ([[90_000, '198.51.100.1'], [7_200, '198.51.100.2'], [60, '203.0.113.9']] as [$secondsAgo, $address]) {
            $this->em()->persist(new SourceEvent($visador, SourceEvent::REJECTED, $now->modify('-'.$secondsAgo.' seconds'), ['user' => 'source', 'address' => $address]));
        }
        $this->em()->flush();

        $this->poller([$this->icecastFixture()])->poll();
        $live = $this->poller([])->snapshot('visador');
        self::assertSame(2, $live?->rejectedLogins);
        self::assertSame(24, $live->rejectedLoginHours);
        self::assertEquals($now->modify('-60 seconds'), $live->lastRejectedAt);
        self::assertSame('203.0.113.9', $live->lastRejectedAddress);
        self::assertSame(['rejected_logins' => 2, 'rejected_login_hours' => 24, 'last_rejected_address' => '203.0.113.9'], array_intersect_key($live->toArray(), ['rejected_logins' => 0, 'rejected_login_hours' => 0, 'last_rejected_address' => 0]));

        $this->service(SettingsRegistry::class)->set('live.rejected_login_window_hours', 1, null);
        $this->poller([$this->icecastFixture()])->poll();
        self::assertSame(1, $this->poller([])->snapshot('visador')?->rejectedLogins);
    }

    public function testPeakTodayKeepsMaximum(): void
    {
        $this->createStation('visador');
        $low = '{"icestats":{"source":{"listenurl":"http://icecast:8000/visador/mp3","listeners":2}}}';
        $poller = $this->poller([$this->icecastFixture(), $low, $low], ['[]', '[]', '[]']);

        $poller->poll();
        $this->clock->modify('+1 hour');
        $poller->poll();
        self::assertSame(2, $poller->snapshot('visador')?->listenersTotal);
        self::assertSame(10, $poller->snapshot('visador')->peakToday, 'Die Spitze des Tages bleibt stehen.');

        $this->clock->modify('2026-12-17 00:05:00');
        $poller->poll();
        self::assertSame(2, $poller->snapshot('visador')?->peakToday, 'Am neuen Tag beginnt die Spitze von vorn.');
    }

    public function testLastStateStaysWhenIcecastAndAgentAreDown(): void
    {
        $this->createStation('visador');
        $poller = $this->poller([$this->icecastFixture(), new \RuntimeException('weg')], ['[{"station":"visador","hash":"x","state":"running","restarts":0,"last_exit":null}]', new \RuntimeException('weg')]);
        $poller->poll();
        $first = $poller->snapshot('visador');

        $this->clock->modify('+5 minutes');
        $poller->poll();
        $second = $poller->snapshot('visador');
        self::assertSame(10, $second?->listenersTotal);
        self::assertSame('running', $second->encoderState);
        self::assertEquals($first?->updatedAt, $second->updatedAt, 'updated_at zeigt das Alter des letzten Stands.');
    }

    public function testSingleSourceObjectFromIcecastIsRead(): void
    {
        $this->createStation('visador');
        $poller = $this->poller(['{"icestats":{"source":{"listenurl":"http://icecast:8000/visador/aac-low","listeners":4}}}']);
        $poller->poll();
        self::assertSame(4, $poller->snapshot('visador')?->listeners['aac-low']);
    }
}
