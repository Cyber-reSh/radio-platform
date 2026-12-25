<?php

declare(strict_types=1);

namespace App\Tests\Recordings;

use App\Recordings\Application\RecordingStore;
use App\Recordings\Domain\RecordedFile;
use PHPUnit\Framework\TestCase;

final class RecordingStoreTest extends TestCase
{
    use RecordingDirectory;

    private const STATION = '01900000-0000-7000-8000-000000000001';
    private const OTHER = '01900000-0000-7000-8000-000000000002';

    private RecordingStore $store;

    protected function setUp(): void
    {
        $this->store = new RecordingStore($this->directory);
    }

    private static function ms(string $time): int
    {
        return (int) (new \DateTimeImmutable($time))->format('Uv');
    }

    /** Eine Stunde Mitschnitt mit 100 Byte je Sekunde. */
    private function hour(string $time, string $station = self::STATION, int $seconds = 3600): string
    {
        $start = self::ms($time);
        $folder = $this->directory.'/'.$station.'/'.gmdate('Y-m-d', intdiv($start, 1000));
        @mkdir($folder, 0777, true);
        file_put_contents($folder.'/'.$start.'.mp3', str_repeat('x', $seconds * 100));
        file_put_contents($folder.'/'.$start.'.idx', implode('', array_map(static fn (int $s): string => pack('J', $s * 100), range(0, $seconds - 1))));

        return $start.'.mp3';
    }

    /**
     * @param list<RecordedFile> $files
     *
     * @return list<string>
     */
    private static function starts(array $files): array
    {
        return array_map(static fn (RecordedFile $f): string => gmdate('d. H:i', intdiv($f->startMs, 1000)), $files);
    }

    public function testFilesOfAPeriodIncludeTheOneThatBeganBefore(): void
    {
        foreach (['2026-12-23T22:00:00Z', '2026-12-23T23:00:00Z', '2026-12-24T00:00:00Z', '2026-12-24T01:00:00Z'] as $time) {
            $this->hour($time);
        }
        $this->hour('2026-12-24T00:00:00Z', self::OTHER);

        self::assertSame(['23. 23:00', '24. 00:00'], self::starts($this->store->files(self::STATION, self::ms('2026-12-23T23:30:00Z'), self::ms('2026-12-24T01:00:00Z'))));
        self::assertSame([], $this->store->files('01900000-0000-7000-8000-000000000003', 0, self::ms('2027-01-01T00:00:00Z')));
    }

    public function testLengthComesFromTheIndex(): void
    {
        $this->hour('2026-12-24T00:00:00Z', seconds: 90);
        $file = $this->store->files(self::STATION, self::ms('2026-12-24T00:00:00Z'), self::ms('2026-12-24T01:00:00Z'))[0];

        self::assertEqualsWithDelta(90000, $file->endMs() - $file->startMs, 50);
        self::assertSame('mp3', $file->codec);
        self::assertSame(9000, $file->bytes);
    }

    public function testFindRefusesForeignNames(): void
    {
        $name = $this->hour('2026-12-24T00:00:00Z');

        self::assertSame($name, $this->store->find(self::STATION, $name)?->name);
        self::assertNull($this->store->find(self::OTHER, $name));
        foreach (['../'.$name, 'x.mp3', '1.mp3', substr($name, 0, -4).'.idx', '9999999999999.mp3'] as $bad) {
            self::assertNull($this->store->find(self::STATION, $bad), $bad);
        }
        self::assertNull($this->store->find('..', $name));
    }

    public function testOldFilesDisappearAfterTheirPeriod(): void
    {
        $this->hour('2026-12-20T10:00:00Z');
        $this->hour('2026-12-21T09:00:00Z');
        $this->hour('2026-12-21T10:00:00Z');
        $this->hour('2026-12-20T10:00:00Z', self::OTHER);

        // Entscheidend ist das Ende: Die Datei von 9 bis 10 Uhr ist um 10 Uhr genau so alt wie die Frist.
        $removed = $this->store->prune(self::STATION, self::ms('2026-12-21T10:00:00Z'), null, false);

        self::assertSame(2, $removed);
        self::assertSame(['21. 10:00'], self::starts($this->store->files(self::STATION, 0, self::ms('2027-01-01T00:00:00Z'))));
        self::assertDirectoryDoesNotExist($this->directory.'/'.self::STATION.'/2026-12-20');
        self::assertCount(1, $this->store->files(self::OTHER, 0, self::ms('2027-01-01T00:00:00Z')));
    }

    public function testStorageLimitRemovesTheOldestFirst(): void
    {
        $this->hour('2026-12-20T10:00:00Z');
        $this->hour('2026-12-20T11:00:00Z');
        $this->hour('2026-12-20T12:00:00Z');
        $usage = $this->store->usage(self::STATION);
        self::assertSame(3 * (360000 + 28800), $usage->bytes);
        self::assertSame(self::ms('2026-12-20T10:00:00Z'), $usage->oldestMs);

        self::assertSame(1, $this->store->prune(self::STATION, 0, 2 * (360000 + 28800), false));
        self::assertSame(['20. 11:00', '20. 12:00'], self::starts($this->store->files(self::STATION, 0, self::ms('2027-01-01T00:00:00Z'))));
    }

    /** Die Datei, die gerade geschrieben wird, bleibt auch bei zu kleiner Obergrenze. */
    public function testTheFileBeingWrittenStays(): void
    {
        $this->hour('2026-12-20T10:00:00Z');
        $this->hour('2026-12-20T11:00:00Z');

        self::assertSame(1, $this->store->prune(self::STATION, 0, 1, true));
        self::assertSame(['20. 11:00'], self::starts($this->store->files(self::STATION, 0, self::ms('2027-01-01T00:00:00Z'))));
    }

    /** Was nicht vom Mitschnitt stammt, fasst das Aufräumen nicht an. */
    public function testForeignFilesStay(): void
    {
        $this->hour('2026-12-20T10:00:00Z');
        $folder = $this->directory.'/'.self::STATION.'/2026-12-20';
        file_put_contents($folder.'/notiz.txt', 'bleibt');
        mkdir($this->directory.'/lost+found');

        $this->store->prune(self::STATION, self::ms('2027-01-01T00:00:00Z'), null, false);

        self::assertFileExists($folder.'/notiz.txt');
        self::assertSame([self::STATION], $this->store->stationIds());
        self::assertDirectoryExists($this->directory.'/lost+found');
    }

    public function testStationIdsNameOnlyStationFolders(): void
    {
        $this->hour('2026-12-20T10:00:00Z', self::OTHER);
        $this->hour('2026-12-20T10:00:00Z');
        file_put_contents($this->directory.'/status.json', '{}');

        self::assertSame([self::STATION, self::OTHER], $this->store->stationIds());
    }

    public function testDaysWithRecordingsInLocalTime(): void
    {
        $this->hour('2026-12-20T10:00:00Z');
        // 23:30 Uhr UTC ist in Berlin schon der nächste Tag.
        $this->hour('2026-12-22T23:30:00Z');

        self::assertSame(['2026-12-20', '2026-12-23'], $this->store->days(self::STATION, new \DateTimeZone('Europe/Berlin')));
    }
}
