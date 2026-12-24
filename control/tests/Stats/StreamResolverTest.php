<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Delivery\Domain\HostAlias;
use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;
use App\Stats\Application\AccessLogParser;
use App\Stats\Application\StreamResolver;
use App\Tests\Support\ApiTestCase;

/**
 * Was der Verteiler abspielt, zählt die Statistik beim selben Stream (Issue 203). Die Adressen stehen in
 * tests/shared/listener-addresses.json; dieselbe Liste prüft der Verteiler in services/balancer/tests/routing.rs.
 */
final class StreamResolverTest extends ApiTestCase
{
    public function testEveryAddressOfTheBalancerCountsForItsStream(): void
    {
        $shared = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/tests/shared/listener-addresses.json'), true, 16, \JSON_THROW_ON_ERROR);
        self::assertSame($shared['out_domain'], $this->service(PlatformConfig::class)->outDomain);
        $stations = $this->seed($shared);
        $this->service(StreamResolver::class)->reload();

        $expected = [];
        $actual = [];
        foreach ($shared['cases'] as $case) {
            $name = $case['host'].(isset($case['port']) ? ' Port '.$case['port'] : '').' '.$case['url'];
            $expected[$name] = $case['stream'];
            $actual[$name] = $this->countedStream($case['host'], $case['port'] ?? null, $case['url'], $stations);
        }
        self::assertGreaterThan(30, \count($expected));
        self::assertSame($expected, $actual);
    }

    /** Die Stream-Nummer von Shoutcast zählt wie beim Verteiler nur eingeschaltete Streams. */
    public function testDisabledStreamsDoNotShiftTheShoutcastNumber(): void
    {
        $station = $this->createStation('visador');
        $mp3 = $station->stream('mp3');
        $aac = $station->stream('aac-high');
        self::assertNotNull($mp3);
        self::assertNotNull($aac);
        $mp3->setShoutcast(true);
        $mp3->setEnabled(false);
        $aac->setShoutcast(true);
        $this->em()->flush();
        $this->service(StreamResolver::class)->reload();
        self::assertSame('visador/aac-high', $this->countedStream('visador.listen.radio.localhost', null, '/stream/1', ['visador' => $station]));
        // Mitschriften kommen verzögert an: Wer kurz vor dem Abschalten hörte, zählt weiter.
        self::assertSame('visador/mp3', $this->countedStream('visador.listen.radio.localhost', null, '/mp3', ['visador' => $station]));
    }

    /** @param array<string, Station> $stations */
    private function countedStream(string $host, ?int $port, string $url, array $stations): ?string
    {
        $access = $this->service(AccessLogParser::class)->parse(json_encode([
            'ClientHost' => '203.0.113.10', 'StartUTC' => '2026-12-16T20:00:00Z', 'Duration' => 60_000_000_000, 'DownstreamStatus' => 200,
            'RequestHost' => $host, 'RequestPath' => $url, 'entryPointName' => $port === null ? 'websecure' : 'legacy-'.$port,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        $target = $access === null ? null : $this->service(StreamResolver::class)->resolve($access);
        if ($target === null) {
            return null;
        }
        foreach ($stations as $slug => $station) {
            foreach ($station->streams() as $stream) {
                if ($stream->id()->toRfc4122() === $target['stream']) {
                    self::assertSame($station->id()->toRfc4122(), $target['station']);

                    return $slug.'/'.$stream->template()->slug();
                }
            }
        }
        self::fail('Die Statistik nennt einen unbekannten Stream.');
    }

    /**
     * @param array{streams: list<array{station: string, stream: string, content_type: string, shoutcast: bool}>, aliases: list<array{host: ?string, port: ?int, path: string, station: string, stream: string}>} $shared
     *
     * @return array<string, Station>
     */
    private function seed(array $shared): array
    {
        $stations = [];
        $wanted = [];
        foreach ($shared['streams'] as $entry) {
            $stations[$entry['station']] ??= $this->createStation($entry['station'], $entry['station']);
            $stream = $stations[$entry['station']]->stream($entry['stream']);
            self::assertNotNull($stream, $entry['stream']);
            self::assertSame($entry['content_type'], $stream->template()->contentType());
            $stream->setShoutcast($entry['shoutcast']);
            $wanted[$stream->id()->toRfc4122()] = true;
        }
        foreach ($stations as $station) {
            foreach ($station->streams() as $stream) {
                $stream->setEnabled(isset($wanted[$stream->id()->toRfc4122()]));
            }
        }
        foreach ($shared['aliases'] as $alias) {
            $station = $stations[$alias['station']];
            $this->em()->persist(new HostAlias($station, $alias['host'], $alias['port'], $alias['path'], HostAlias::KIND_STREAM, $station->stream($alias['stream']), null));
        }
        $this->em()->flush();

        return $stations;
    }
}
