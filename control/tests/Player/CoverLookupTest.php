<?php

declare(strict_types=1);

namespace App\Tests\Player;

use App\Player\Application\CoverLookup;
use App\Player\Domain\CoverArt;
use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CoverLookupTest extends ApiTestCase
{
    /** @var list<array{string, string, array<string, mixed>}> */
    private array $requests = [];

    /** @param list<MockResponse> $responses */
    private function lookup(array $responses, MockClock $clock): CoverLookup
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = [$method, $url, $options];

            return array_shift($responses) ?? new MockResponse('', ['error' => 'keine Antwort vorgesehen']);
        });

        return new CoverLookup($this->em(), $client, $this->service(SettingsRegistry::class), $clock, new NullLogger(), new ArrayAdapter());
    }

    private static function itunes(string $art): MockResponse
    {
        return new MockResponse(json_encode(['results' => [['artworkUrl100' => $art]]], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
    }

    public function testCoverCachedAndMissRespected(): void
    {
        $clock = new MockClock('2026-12-19 12:00:00');
        $lookup = $this->lookup([
            self::itunes('https://is1.example/abc/100x100bb.jpg'),
            new MockResponse('{"results":[]}', ['response_headers' => ['content-type' => 'application/json']]),
            self::itunes('https://is1.example/neu/100x100bb.jpg'),
        ], $clock);

        self::assertSame('https://is1.example/abc/600x600bb.jpg', $lookup->find('Fleetwood Mac', 'Dreams'));
        self::assertSame('https://is1.example/abc/600x600bb.jpg', $lookup->find('fleetwood mac', 'DREAMS'));
        self::assertCount(1, $this->requests, 'Zweiter Aufruf kommt aus dem Zwischenspeicher');
        self::assertSame('Fleetwood Mac Dreams', $this->requests[0][2]['query']['term']);

        self::assertNull($lookup->find('Unbekannt', 'Nirgends'));
        self::assertNull($lookup->find('Unbekannt', 'Nirgends'));
        self::assertCount(2, $this->requests, 'Fehlschlag wird gemerkt');

        $clock->modify('+8 days');
        self::assertSame('https://is1.example/neu/600x600bb.jpg', $lookup->find('Unbekannt', 'Nirgends'));
        self::assertCount(3, $this->requests, 'Nach player.cover_miss_ttl wird neu gesucht');
    }

    public function testMissTtlFromSetting(): void
    {
        $user = $this->createUser();
        $this->service(SettingsRegistry::class)->set('player.cover_miss_ttl', 1, $user);
        $clock = new MockClock('2026-12-19 12:00:00');
        $lookup = $this->lookup([new MockResponse('{"results":[]}'), new MockResponse('{"results":[]}')], $clock);
        $lookup->find('A', 'B');
        $clock->modify('+2 days');
        $lookup->find('A', 'B');
        self::assertCount(2, $this->requests);
    }

    public function testCoverTimeoutGivesNull(): void
    {
        $user = $this->createUser();
        $this->service(SettingsRegistry::class)->set('player.cover_timeout', 1, $user);
        $lookup = $this->lookup([new MockResponse('', ['error' => 'Idle timeout reached'])], new MockClock());
        self::assertNull($lookup->find('Fleetwood Mac', 'Dreams'));
        self::assertSame(1.0, $this->requests[0][2]['max_duration']);
    }

    /** Issue 198: Ein Ausfall der Bilddatenbank galt wie „kein Cover vorhanden“ und sperrte den Titel für Tage. */
    public function testOutageIsRetriedAfterAShortPause(): void
    {
        $this->service(SettingsRegistry::class)->set('player.cover_retry_seconds', 60, null);
        $clock = new MockClock('2026-12-19 12:00:00');
        $lookup = $this->lookup([
            new MockResponse('', ['error' => 'Idle timeout reached']),
            new MockResponse('Wartung', ['http_code' => 503]),
            self::itunes('https://is1.example/abc/100x100bb.jpg'),
        ], $clock);

        self::assertNull($lookup->find('Fleetwood Mac', 'Dreams'));
        $clock->modify('+59 seconds');
        self::assertNull($lookup->find('Fleetwood Mac', 'Dreams'));
        self::assertCount(1, $this->requests, 'Während der Pause fragt niemand erneut');

        $clock->modify('+2 seconds');
        self::assertNull($lookup->find('Fleetwood Mac', 'Dreams'));
        self::assertCount(2, $this->requests);
        $clock->modify('+61 seconds');
        self::assertSame('https://is1.example/abc/600x600bb.jpg', $lookup->find('Fleetwood Mac', 'Dreams'));
        self::assertSame('https://is1.example/abc/600x600bb.jpg', $lookup->cached('Fleetwood Mac', 'Dreams'));
    }

    public function testOutageLeavesNoMissBehind(): void
    {
        $lookup = $this->lookup([new MockResponse('', ['error' => 'Idle timeout reached'])], new MockClock());
        $lookup->find('Fleetwood Mac', 'Dreams');
        self::assertSame(0, $this->em()->getRepository(CoverArt::class)->count([]));
    }

    public function testCoverSourceOff(): void
    {
        $user = $this->createUser();
        $this->service(SettingsRegistry::class)->set('player.cover_source', 'off', $user);
        $lookup = $this->lookup([], new MockClock());
        self::assertNull($lookup->find('Fleetwood Mac', 'Dreams'));
        self::assertSame([], $this->requests);
    }

    public function testItunesSizeRewritten(): void
    {
        $user = $this->createUser();
        $this->service(SettingsRegistry::class)->set('player.cover_size', 300, $user);
        $lookup = $this->lookup([self::itunes('https://is1.example/x/100x100bb.jpg')], new MockClock());
        self::assertSame('https://is1.example/x/300x300bb.jpg', $lookup->find('A', 'B'));
    }

    /** Issue 237: Ohne Land sucht Apple im Katalog der USA, dort fehlen viele deutsche Titel. */
    public function testItunesSearchNamesTheCatalogueCountry(): void
    {
        $lookup = $this->lookup([self::itunes('https://is1.example/de/100x100bb.jpg'), self::itunes('https://is1.example/at/100x100bb.jpg')], new MockClock());
        $lookup->find('Unheilig', 'Wunderschön');
        self::assertSame('DE', $this->requests[0][2]['query']['country']);

        $this->service(SettingsRegistry::class)->set('player.cover_country', 'AT', null);
        self::assertSame('https://is1.example/at/600x600bb.jpg', $lookup->find('Unheilig', 'Wunderschön'), 'Ein anderes Land gilt sofort, auch für schon gesuchte Titel.');
        self::assertSame('AT', $this->requests[1][2]['query']['country']);
    }

    public function testCountryIsCheckedWithAReadableMessage(): void
    {
        $this->expectExceptionMessage('zum Beispiel DE');
        $this->service(SettingsRegistry::class)->set('player.cover_country', 'Deutschland', null);
    }

    public function testOutageIsVisibleToTheCaller(): void
    {
        $this->service(SettingsRegistry::class)->set('player.cover_retry_seconds', 60, null);
        $clock = new MockClock('2026-12-19 12:00:00');
        $lookup = $this->lookup([new MockResponse('', ['error' => 'Idle timeout reached']), new MockResponse('{"results":[]}')], $clock);
        $lookup->find('Fleetwood Mac', 'Dreams');
        self::assertTrue($lookup->isPaused('Fleetwood Mac', 'Dreams'));
        self::assertFalse($lookup->isPaused('Fleetwood Mac', 'Everywhere'));
        $clock->modify('+61 seconds');
        $lookup->find('Fleetwood Mac', 'Dreams');
        self::assertFalse($lookup->isPaused('Fleetwood Mac', 'Dreams'), '„Kein Cover vorhanden“ ist eine Antwort und keine Störung.');
    }

    public function testMusicbrainzUsesArchive(): void
    {
        $user = $this->createUser();
        $this->service(SettingsRegistry::class)->set('player.cover_source', 'musicbrainz', $user);
        $release = '0a1b2c3d-1111-2222-3333-444455556666';
        $lookup = $this->lookup([new MockResponse(json_encode(['recordings' => [['releases' => [['id' => $release]]]]], \JSON_THROW_ON_ERROR))], new MockClock());
        self::assertSame('https://coverartarchive.org/release/'.$release.'/front-1200', $lookup->find('A "Band"', 'B'));
        self::assertSame('artist:"A \"Band\"" AND recording:"B"', $this->requests[0][2]['query']['query']);
    }

    public function testNoArtistMeansNoLookup(): void
    {
        $lookup = $this->lookup([], new MockClock());
        self::assertNull($lookup->find(null, 'Nur Titel'));
        self::assertSame([], $this->requests);
    }
}
