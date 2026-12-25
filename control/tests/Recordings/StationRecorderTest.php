<?php

declare(strict_types=1);

namespace App\Tests\Recordings;

use App\Recordings\Application\RecorderTiming;
use App\Recordings\Application\RecordingStore;
use App\Recordings\Application\StationRecorder;
use App\Recordings\Domain\RecordedFile;
use PHPUnit\Framework\TestCase;

/** Der Weg vom Stream in die Dateien: Beginn, Wechsel zur vollen Stunde, Unterbrechung, Lücke. */
final class StationRecorderTest extends TestCase
{
    use RecordingDirectory;

    private const STATION = '01900000-0000-7000-8000-000000000001';
    private const FRAME = AudioFixture::MP3_FRAME_MS;

    private RecordingStore $store;
    private int $sent = 0;

    protected function setUp(): void
    {
        $this->store = new RecordingStore($this->directory);
    }

    private static function ms(string $time): int
    {
        return (int) (new \DateTimeImmutable($time))->format('Uv');
    }

    private function recorder(int $resumeAfter = 0, int $fileMinutes = 60): StationRecorder
    {
        return new StationRecorder($this->store, self::STATION, 'mp3', new RecorderTiming($fileMinutes, 2, 10, 3), $resumeAfter);
    }

    /** Sendet Ton in Echtzeit: ab $from, je Schritt eine Sekunde (rund 42 Rahmen). */
    private function live(StationRecorder $recorder, int $from, int $seconds): int
    {
        $framesDone = 0;
        for ($second = 1; $second <= $seconds; ++$second) {
            $due = intdiv($second * 1000, self::FRAME);
            $recorder->feed(AudioFixture::mp3($due - $framesDone, $this->sent), $from + $second * 1000);
            $this->sent += $due - $framesDone;
            $framesDone = $due;
        }

        return $from + $seconds * 1000;
    }

    /** @return list<RecordedFile> */
    private function files(): array
    {
        return $this->store->files(self::STATION, self::ms('2026-12-01T00:00:00Z'), self::ms('2027-01-01T00:00:00Z'));
    }

    public function testStartCountsTheAudioThatIcecastSendsAhead(): void
    {
        $start = self::ms('2026-12-24T13:10:00Z');
        $recorder = $this->recorder();
        // Icecast schickt gleich zu Beginn 8 Sekunden, die schon gelaufen sind.
        $recorder->feed(AudioFixture::mp3(334), $start);
        $this->sent = 334;
        $this->live($recorder, $start, 20);
        $recorder->close();

        $files = $this->files();
        self::assertCount(1, $files);
        self::assertEqualsWithDelta($start - 334 * self::FRAME, $files[0]->startMs, 100);
        self::assertEqualsWithDelta($start + 20000, $files[0]->endMs(), 200);
        self::assertSame(0, AudioFixture::firstNumber($files[0]->read(0, 400)));
    }

    public function testNewFileBeginsAtTheFullHourWithoutLosingAFrame(): void
    {
        $start = self::ms('2026-12-24T13:59:30Z');
        $recorder = $this->recorder();
        $this->live($recorder, $start, 60);
        $recorder->close();

        $files = $this->files();
        self::assertCount(2, $files);
        self::assertSame('2026-12-24', basename(\dirname($files[1]->path)));
        self::assertEqualsWithDelta(self::ms('2026-12-24T14:00:00Z'), $files[1]->startMs, 60);
        self::assertGreaterThanOrEqual(self::ms('2026-12-24T14:00:00Z'), $files[1]->startMs);
        $first = $files[0]->read(0, $files[0]->bytes);
        $second = $files[1]->read(0, $files[1]->bytes);
        self::assertSame(AudioFixture::lastNumber($first) + 1, AudioFixture::firstNumber($second));
        self::assertStringStartsWith("\xFF\xFB", $second);
    }

    public function testShorterFilesFollowTheSetting(): void
    {
        $recorder = $this->recorder(fileMinutes: 10);
        $this->live($recorder, self::ms('2026-12-24T13:19:50Z'), 20);
        $recorder->close();

        $files = $this->files();
        self::assertCount(2, $files);
        self::assertEqualsWithDelta(self::ms('2026-12-24T13:20:00Z'), $files[1]->startMs, 60);
    }

    /** Nach einer Unterbrechung schickt Icecast wieder Ton von vorher; was schon im Mitschnitt steht, kommt nicht doppelt. */
    public function testReconnectContinuesWhereTheRecordingEnded(): void
    {
        $start = self::ms('2026-12-24T13:10:00Z');
        $recorder = $this->recorder();
        $end = $this->live($recorder, $start, 30);
        $recorder->close();
        $recorded = $recorder->endMs();
        self::assertEqualsWithDelta($end, $recorded, 100);

        // Drei Sekunden später steht die Verbindung wieder und beginnt acht Sekunden in der Vergangenheit.
        $again = $end + 3000;
        $back = $this->sent - intdiv(5000, self::FRAME);
        $second = $this->recorder((int) $recorded);
        $second->feed(AudioFixture::mp3(intdiv(8000, self::FRAME), $back), $again);
        $this->sent = $back + intdiv(8000, self::FRAME);
        $this->live($second, $again, 10);
        $second->close();

        $files = $this->files();
        self::assertCount(2, $files);
        self::assertGreaterThanOrEqual($recorded, $files[1]->startMs);
        self::assertEqualsWithDelta($recorded, $files[1]->startMs, 150);
        self::assertEqualsWithDelta(AudioFixture::lastNumber($files[0]->read(0, $files[0]->bytes)), AudioFixture::firstNumber($files[1]->read(0, 400)), 6);
    }

    /** Fehlt der Quelle Ton, läuft die Uhr weiter: Danach beginnt eine neue Datei mit der richtigen Zeit. */
    public function testMissingAudioStartsANewFileAtTheRightTime(): void
    {
        $start = self::ms('2026-12-24T13:10:00Z');
        $recorder = $this->recorder();
        $stop = $this->live($recorder, $start, 30);
        $resume = $stop + 20000;
        $this->live($recorder, $resume, 40);
        $recorder->close();

        $files = $this->files();
        self::assertCount(2, $files);
        self::assertEqualsWithDelta($resume + 40000, $files[1]->endMs(), 300);
        // Bis die Abweichung feststeht, laufen höchstens zwei Prüfabstände.
        self::assertLessThanOrEqual($resume + 21000, $files[1]->startMs);
    }

    /** Ein kurzer Stau im Netz holt sich ein und ändert nichts. */
    public function testShortStallKeepsTheFile(): void
    {
        $start = self::ms('2026-12-24T13:10:00Z');
        $recorder = $this->recorder();
        $stop = $this->live($recorder, $start, 30);
        $late = intdiv(15000, self::FRAME);
        $recorder->feed(AudioFixture::mp3($late, $this->sent), $stop + 15000);
        $this->sent += $late;
        $this->live($recorder, $stop + 15000, 30);
        $recorder->close();

        self::assertCount(1, $this->files());
    }

    public function testTimeInsideTheFileLeadsToTheRightFrame(): void
    {
        $start = self::ms('2026-12-24T13:10:00Z');
        $recorder = $this->recorder();
        $this->live($recorder, $start, 60);
        $recorder->close();

        $file = $this->files()[0];
        [$from, $to] = $file->byteRange($start + 20000, $start + 30000);
        $cut = $file->read($from, $to - $from);
        self::assertStringStartsWith("\xFF\xFB", $cut);
        self::assertSame(0, \strlen($cut) % AudioFixture::MP3_FRAME_BYTES);
        self::assertEqualsWithDelta(intdiv(20000, self::FRAME), AudioFixture::firstNumber($cut), 45);
        self::assertEqualsWithDelta(intdiv(30000, self::FRAME), AudioFixture::lastNumber($cut), 45);
        self::assertGreaterThanOrEqual(10000, substr_count($cut, '#') * self::FRAME);
    }

    public function testRangeOutsideTheFileEndsAtItsEdges(): void
    {
        $start = self::ms('2026-12-24T13:10:00Z');
        $recorder = $this->recorder();
        $this->live($recorder, $start, 10);
        $recorder->close();

        $file = $this->files()[0];
        self::assertSame([0, $file->bytes], $file->byteRange($start - 60000, $start + 60000));
    }

    public function testTooShortConnectionLeavesNoFile(): void
    {
        $recorder = $this->recorder();
        $recorder->feed(AudioFixture::mp3(10), self::ms('2026-12-24T13:10:00Z'));
        $recorder->close();

        self::assertSame([], $this->files());
        self::assertNull($recorder->endMs());
    }

    public function testUnwritableFolderIsReportedWithTheReason(): void
    {
        file_put_contents($this->directory.'/'.self::STATION, 'keine Ablage');
        $recorder = $this->recorder();

        $this->expectException(\App\Recordings\Application\RecordingFailed::class);
        $this->expectExceptionMessageMatches('~lässt sich nicht (anlegen|schreiben)~');
        $this->live($recorder, self::ms('2026-12-24T13:10:00Z'), 10);
    }
}
