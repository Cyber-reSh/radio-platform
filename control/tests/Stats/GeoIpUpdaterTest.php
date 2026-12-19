<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Stats\Infrastructure\DbIpGeoLookup;
use App\Stats\Infrastructure\GeoIpUpdateFailed;
use App\Stats\Infrastructure\GeoIpUpdater;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GeoIpUpdaterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/geoip-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testDownloadsMonthAndSwapsFiles(): void
    {
        $requested = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;
            $file = str_contains($url, 'asn') ? 'asn.mmdb' : 'city.mmdb';

            return new MockResponse((string) gzencode((string) file_get_contents(__DIR__.'/../Fixtures/geoip/'.$file)));
        });
        $updater = $this->updater($http, '2027-03-02 10:00:00');

        self::assertSame(['c.mmdb' => 'auf 2027-03 aktualisiert', 'a.mmdb' => 'auf 2027-03 aktualisiert'], $updater->update());
        self::assertSame(['https://geo.test/city-2027-03.mmdb.gz', 'https://geo.test/asn-2027-03.mmdb.gz'], $requested);
        $geo = (new DbIpGeoLookup($this->dir, 'c.mmdb', 'a.mmdb', new NullLogger()))->lookup('203.0.113.5');
        self::assertSame(['DE', 'Wismar', 64500], [$geo->country, $geo->city, $geo->asn]);

        self::assertSame('schon auf dem Stand 2027-03', $updater->update()['c.mmdb']);
        self::assertCount(2, $requested, 'Kein zweiter Abruf im selben Monat');
    }

    public function testMissingMonthIsExplained(): void
    {
        $updater = $this->updater(new MockHttpClient(new MockResponse('', ['http_code' => 404])), '2027-04-01 00:05:00');
        $this->expectException(GeoIpUpdateFailed::class);
        $this->expectExceptionMessage('antwortet mit 404');
        $updater->update();
    }

    public function testBrokenFileKeepsPreviousDatabase(): void
    {
        mkdir($this->dir);
        copy(__DIR__.'/../Fixtures/geoip/city.mmdb', $this->dir.'/c.mmdb');
        $updater = $this->updater(new MockHttpClient(new MockResponse((string) gzencode('kein mmdb'))), '2027-05-01 00:00:00');
        try {
            $updater->update();
            self::fail('Eine kaputte Datei darf nicht übernommen werden.');
        } catch (GeoIpUpdateFailed $e) {
            self::assertStringContainsString('bisherige Datenbank bleibt', $e->getMessage());
        }
        self::assertFileEquals(__DIR__.'/../Fixtures/geoip/city.mmdb', $this->dir.'/c.mmdb');
        self::assertFileDoesNotExist($this->dir.'/c.mmdb.download');
    }

    /** Die Stadt-Datenbank ist entpackt über 130 MB groß; am Stück entpackt sprengte sie den Worker (#47). */
    public function testLargeFileIsUnpackedInChunks(): void
    {
        $packed = (string) gzencode(str_repeat('A', 64 * 1024 * 1024), 9);
        $updater = $this->updater(new MockHttpClient(new MockResponse($packed)), '2027-06-01 00:00:00');
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            $updater->update();
            self::fail('Die Datei ist keine mmdb-Datenbank und darf nicht übernommen werden.');
        } catch (GeoIpUpdateFailed $e) {
            self::assertStringContainsString('keine lesbare mmdb-Datenbank', $e->getMessage());
        }
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before, 'Entpacken braucht Speicher in der Größe der Datei');
        self::assertFileDoesNotExist($this->dir.'/c.mmdb.download');
    }

    public function testMissingDatabaseLeavesFieldsEmpty(): void
    {
        $geo = (new DbIpGeoLookup($this->dir, 'fehlt.mmdb', 'fehlt-auch.mmdb', new NullLogger()))->lookup('203.0.113.5');
        self::assertSame([null, null, null, null], [$geo->country, $geo->region, $geo->city, $geo->asn]);
    }

    private function updater(MockHttpClient $http, string $now): GeoIpUpdater
    {
        return new GeoIpUpdater($http, new MockClock($now), $this->dir, 'c.mmdb', 'a.mmdb', 'https://geo.test/city-{month}.mmdb.gz', 'https://geo.test/asn-{month}.mmdb.gz');
    }
}
