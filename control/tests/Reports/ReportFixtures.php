<?php

declare(strict_types=1);

namespace App\Tests\Reports;

use App\Stations\Domain\Station;
use App\Stats\Application\Aggregator;
use App\Stats\Application\PeriodCloser;
use App\Tests\Stats\StatsFixtures;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Ein abgeschlossener November mit den Sitzungen aus StatsFixtures und zwei weiteren Sitzungen. */
trait ReportFixtures
{
    use StatsFixtures;

    /** Gültiges PNG (Pink und Weiß, mit $noise zufällige Pixel, die sich nicht packen lassen), ohne Bildbibliothek gebaut. */
    private static function png(int $width = 40, int $height = 20, bool $noise = false): string
    {
        $raw = '';
        for ($y = 0; $y < $height; ++$y) {
            $raw .= "\0";
            for ($x = 0; $x < $width; ++$x) {
                $raw .= $noise ? random_bytes(3) : ($x < $width / 2 ? "\xd6\x1f\x7a" : "\xff\xff\xff");
            }
        }
        $chunk = static fn (string $type, string $data): string => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress($raw)).$chunk('IEND', '');
    }

    private function closedNovember(Station $station): void
    {
        $this->seedSessions($station);
        $this->session($station, 'g', '2026-11-12 08:00:00', '2026-11-12 09:30:00', 'mp3', 'radiode', 'Hamburg', 'Chrome');
        $this->session($station, 'h', '2026-11-20 18:00:00', '2026-11-20 18:45:00', 'aac-high', 'web', 'Mecklenburg-Vorpommern', 'VLC');
        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($station->id()->toRfc4122(), new \DateTimeImmutable('2026-11-12 08:00:00'), new \DateTimeImmutable('2026-11-20 19:00:00'));
        while ($aggregator->run() > 0) {
        }
        $this->at('2026-12-10 12:00:00');
        $this->service(PeriodCloser::class)->closeDue();
    }

    private function at(string $moment): void
    {
        Clock::set(new MockClock($moment, 'Europe/Berlin'));
    }

    private function uploadLogo(string $slug, string $content, string $name = 'logo.png'): void
    {
        $path = tempnam(sys_get_temp_dir(), 'logo');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->client->request('POST', '/api/stations/'.$slug.'/logo', [], ['logo' => new UploadedFile($path, $name, null, null, true)], ['HTTP_ACCEPT' => 'application/json']);
    }
}
