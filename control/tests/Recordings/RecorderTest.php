<?php

declare(strict_types=1);

namespace App\Tests\Recordings;

use App\Recordings\Application\Recorder;
use App\Recordings\Application\RecorderStatus;
use App\Recordings\Application\RecordingPlan;
use App\Recordings\Application\RecordingStore;
use App\Recordings\Domain\RecordedFile;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/** Der Dienst „recorder“: welche Sender er mitschneidet, was bei Störungen passiert und was er meldet. */
final class RecorderTest extends ApiTestCase
{
    use RecordingDirectory;

    private MockClock $clock;
    private RecordingStore $store;
    private RecorderStatus $status;
    private FakeStreams $streams;
    private int $freeGb = 500;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-24T13:10:00Z');
        $this->store = new RecordingStore($this->directory);
        $this->status = new RecorderStatus($this->directory.'/status.json', $this->service(SettingsRegistry::class));
    }

    private function station(string $slug = 'visador', bool $recording = true, ?string $stream = null, ?int $days = null): Station
    {
        $station = $this->createStation($slug, ucfirst($slug));
        $station->configureRecording($recording, $stream, $days);
        $this->em()->flush();

        return $station;
    }

    /** @param \Closure(string, int): (string|\Throwable|null)|null $content */
    private function recorder(?\Closure $content = null, int $status = 200, ?RecordingPlan $plan = null): Recorder
    {
        $this->streams = new FakeStreams($this->clock, $content ?? FakeStreams::audio(), $status);

        return new Recorder($this->em(), $this->service(Connection::class), $this->service(SettingsRegistry::class), $plan ?? new RecordingPlan($this->em(), $this->service(SettingsRegistry::class)), $this->store, $this->status,
            $this->streams, $this->service(PlatformConfig::class), $this->clock, new NullLogger(), fn (): int => $this->freeGb * 1_000_000_000);
    }

    private function runFor(Recorder $recorder, int $seconds): void
    {
        $end = $this->clock->now()->getTimestamp() + $seconds;
        for ($i = 0; $i < 10000 && $this->clock->now()->getTimestamp() < $end; ++$i) {
            $recorder->tick();
        }
        self::assertGreaterThanOrEqual($end, $this->clock->now()->getTimestamp(), 'Der Rekorder kommt nicht voran.');
    }

    /** @return list<RecordedFile> */
    private function files(Station $station): array
    {
        return $this->store->files($station->id()->toRfc4122(), 0, 4_000_000_000_000);
    }

    public function testRecordsOnlyStationsThatAskedForIt(): void
    {
        $visador = $this->station();
        $wismar = $this->station('wismar', false);
        $recorder = $this->recorder();

        $this->runFor($recorder, 60);
        $recorder->close();

        self::assertSame(['http://127.0.0.1:8000/visador/mp3'], $this->streams->requested);
        self::assertCount(1, $this->files($visador));
        self::assertGreaterThan(50, intdiv($this->files($visador)[0]->endMs() - $this->files($visador)[0]->startMs, 1000));
        self::assertSame([], $this->files($wismar));
    }

    public function testChosenStreamAndSwitchingOff(): void
    {
        $station = $this->station(stream: 'aac-high');
        $recorder = $this->recorder(static fn (string $url, int $second): string => AudioFixture::aac(intdiv($second * 48000, 1024) - intdiv(($second - 1) * 48000, 1024)));
        $this->runFor($recorder, 40);
        self::assertStringEndsWith('/visador/aac-high', $this->streams->requested[0]);
        self::assertSame(['/visador/aac-high'], $this->status->ownMounts($this->clock->now()));

        $station = $this->em()->find(Station::class, $station->id());
        self::assertNotNull($station);
        $station->configureRecording(false, null, null);
        $this->em()->flush();
        $this->runFor($recorder, 60);

        self::assertCount(1, $this->files($station));
        self::assertSame('aac', $this->files($station)[0]->codec);
        self::assertLessThan(75000, $this->files($station)[0]->endMs() - $this->files($station)[0]->startMs);
        self::assertSame([], $this->status->ownMounts($this->clock->now()));
        self::assertCount(1, $this->streams->requested);
    }

    public function testBrokenConnectionComesBackByItself(): void
    {
        $station = $this->station();
        $recorder = $this->recorder(static fn (string $url, int $second): ?string => $second > 30 ? null : FakeStreams::audio()($url, $second));
        $this->runFor($recorder, 70);
        $recorder->close();

        self::assertGreaterThanOrEqual(2, \count($this->streams->requested));
        self::assertGreaterThanOrEqual(2, \count($this->files($station)));
    }

    public function testMissingStreamIsReportedWithTheReasonAndTriedAgain(): void
    {
        $station = $this->station();
        $recorder = $this->recorder(status: 404);
        $this->runFor($recorder, 40);

        self::assertGreaterThan(5, \count($this->streams->requested));
        $report = $this->status->read()?->station($station->id()->toRfc4122());
        self::assertNotNull($report);
        self::assertSame('waiting', $report->state);
        self::assertStringContainsString('Icecast kennt den Stream „mp3“ gerade nicht', (string) $report->message);
        self::assertSame([], $this->files($station));
    }

    /** Eine volle Platte beendet nur den Mitschnitt; ist wieder Platz, geht es weiter. */
    public function testLittleSpacePausesTheRecording(): void
    {
        $station = $this->station();
        $recorder = $this->recorder();
        $this->runFor($recorder, 40);
        self::assertSame('recording', $this->status->read()?->station($station->id()->toRfc4122())?->state);

        $this->freeGb = 9;
        $this->runFor($recorder, 60);
        $report = $this->status->read();
        self::assertNotNull($report);
        self::assertTrue($report->paused);
        self::assertSame('paused', $report->station($station->id()->toRfc4122())?->state);
        self::assertSame([], $this->status->ownMounts($this->clock->now()));
        $before = \count($this->files($station));

        // Knapp über der Grenze bleibt es bei der Pause, sonst wechselt der Zustand ständig.
        $this->freeGb = 10;
        $this->runFor($recorder, 60);
        self::assertTrue($this->status->read()?->paused);

        $this->freeGb = 12;
        $this->runFor($recorder, 60);
        self::assertFalse($this->status->read()?->paused);
        self::assertCount($before + 1, $this->files($station));
    }

    public function testStreamWithoutDataIsConnectedAgain(): void
    {
        $this->station();
        $recorder = $this->recorder(static fn (): string => '');
        $this->runFor($recorder, 60);

        self::assertGreaterThanOrEqual(2, \count($this->streams->requested));
        self::assertLessThanOrEqual(4, \count($this->streams->requested));
    }

    public function testRetentionRemovesOldFilesOfEveryStation(): void
    {
        $short = $this->station(days: 2);
        $off = $this->station('wismar', false, days: 2);
        $unknown = '01900000-0000-7000-8000-000000000009';
        $write = function (string $stationId, string $time): void {
            $writer = $this->store->create($stationId, 'mp3', (int) (new \DateTimeImmutable($time))->format('Uv'));
            foreach (str_split(AudioFixture::mp3(100), AudioFixture::MP3_FRAME_BYTES) as $frame) {
                $writer->append($frame, AudioFixture::MP3_FRAME_MS);
            }
            $writer->flush();
            $writer->close();
        };
        foreach ([$short->id()->toRfc4122(), $off->id()->toRfc4122()] as $id) {
            $write($id, '2026-12-22T12:00:00Z');
            $write($id, '2026-12-23T12:00:00Z');
        }
        // Ein Sender, den die Datenbank nicht kennt, behält seine Dateien für die Vorgabe von 42 Tagen.
        $write($unknown, '2026-11-01T12:00:00Z');
        $write($unknown, '2026-12-01T12:00:00Z');

        $recorder = $this->recorder(status: 404);
        $this->runFor($recorder, 5);

        self::assertCount(1, $this->files($short));
        self::assertCount(1, $this->files($off));
        self::assertCount(1, $this->store->files($unknown, 0, 4_000_000_000_000));

        // Aus heißt: Auch die letzte Datei geht, sobald ihre Frist vorbei ist.
        $this->clock->sleep(86400);
        $this->runFor($recorder, 5);
        self::assertSame([], $this->files($off));
        self::assertSame([], $this->files($short));
    }

    public function testStorageLimitOfTheOperator(): void
    {
        $station = $this->station();
        $id = $station->id()->toRfc4122();
        foreach (['2026-12-24T09:00:00Z', '2026-12-24T10:00:00Z', '2026-12-24T11:00:00Z'] as $time) {
            $folder = $this->directory.'/'.$id.'/2026-12-24';
            @mkdir($folder, 0o777, true);
            $handle = fopen($folder.'/'.(new \DateTimeImmutable($time))->format('Uv').'.mp3', 'wb');
            self::assertNotFalse($handle);
            // Leerraum belegt keinen Platz, zählt aber mit seiner Größe.
            ftruncate($handle, 600_000_000);
            fclose($handle);
        }
        $this->service(SettingsRegistry::class)->set('recording.station_max_gb', 1, null);

        $this->runFor($this->recorder(status: 404), 5);

        self::assertCount(1, $this->files($station));
    }

    /** Ohne Datenbank läuft der Mitschnitt mit dem letzten Stand weiter. */
    public function testRecordingGoesOnWithoutTheDatabase(): void
    {
        $station = $this->station();
        $broken = false;
        $plan = new class(new RecordingPlan($this->em(), $this->service(SettingsRegistry::class)), $broken) extends RecordingPlan {
            public function __construct(private readonly RecordingPlan $inner, private bool &$broken)
            {
            }

            public function load(): array
            {
                return $this->broken ? throw new \RuntimeException('Datenbank weg') : $this->inner->load();
            }
        };
        $recorder = $this->recorder(plan: $plan);
        $this->runFor($recorder, 40);
        $broken = true;
        $this->runFor($recorder, 120);
        $recorder->close();

        self::assertCount(1, $this->files($station));
        self::assertGreaterThan(140_000, $this->files($station)[0]->endMs() - $this->files($station)[0]->startMs);
        self::assertSame('recording', $this->status->read()?->station($station->id()->toRfc4122())?->state);
    }
}
