<?php

declare(strict_types=1);

namespace App\Tests\Player;

use App\Delivery\Domain\CustomHost;
use App\Encoder\Domain\TrackPlay;
use App\Reports\Domain\StationBranding;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;

final class PublicPlayerControllerTest extends ApiTestCase
{
    private const HOST = ['Host' => 'visador.listen.radio.localhost'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->service(SettingsRegistry::class)->set('player.cover_source', 'off', null);
    }

    /** @param array<string, mixed> $options */
    private function createPlayer(array $options = ['stream' => 'aac-high', 'fallback_stream' => 'mp3']): string
    {
        $this->login($this->createUser());
        $this->createStation();
        $id = $this->json('POST', '/api/stations/visador/players', ['name' => 'Seitenleiste', 'src' => 'hlsports', 'options' => $options])['id'];
        $this->client->request('GET', '/api/logout');

        return $id;
    }

    private function header(string $name): ?string
    {
        return $this->client->getResponse()->headers->get($name);
    }

    public function testPlayerJsonAndCors(): void
    {
        $id = $this->createPlayer();
        $body = $this->json('GET', '/player/'.$id.'.json', null, self::HOST);
        $this->assertStatus(200);
        self::assertSame('*', $this->header('Access-Control-Allow-Origin'));
        self::assertSame('glass', $body['options']['style']);
        self::assertSame('https://visador.listen.radio.localhost', $body['base_url']);
        self::assertSame('https://visador.listen.radio.localhost/aac-high?src=hlsports', $body['streams']['aac-high']['url']);
        self::assertArrayHasKey('mp3', $body['streams']);
        self::assertSame([1, 2, 5, 10, 30], $body['timing']['retry_delays']);
        self::assertSame(3, $body['timing']['decode_retries']);
        self::assertSame('Visador Radio', $body['station']['name']);
        self::assertNull($body['station']['logo_url']);
        self::assertNull($this->header('Set-Cookie'));
        self::assertNull($body['hls'], 'Ohne die Option nennt der Player kein HLS');
        self::assertFalse($body['options']['hls']);
    }

    public function testHlsIsOfferedWhenPlayerAndStationHaveIt(): void
    {
        $id = $this->createPlayer();
        $this->login($this->em()->getRepository(\App\Accounts\Domain\User::class)->findOneBy([]) ?? self::fail('Konto fehlt'));
        $this->json('PATCH', '/api/stations/visador', ['hls_enabled' => true]);
        $this->assertStatus(200);
        self::assertNull($this->json('GET', '/player/'.$id.'.json', null, self::HOST)['hls'], 'Der Player hat HLS nicht gewählt');

        $this->json('PATCH', '/api/stations/visador/players/'.$id, ['options' => ['hls' => true]]);
        $this->assertStatus(200);
        $this->client->request('GET', '/api/logout');
        $version = trim((string) $this->json('GET', '/api/meta')['version']);
        $hls = $this->json('GET', '/player/'.$id.'.json', null, self::HOST)['hls'];
        self::assertSame([
            'url' => 'https://visador.listen.radio.localhost/hls/live.m3u8?src=hlsports&player='.$id,
            'script_url' => 'https://visador.listen.radio.localhost/player/hls-'.$version.'.js',
            'script_integrity' => 'sha384-'.base64_encode((string) hash_file('sha384', __DIR__.'/../Fixtures/player-hls.js', true)),
            'max_errors' => 5,
        ], $hls);

        $this->service(SettingsRegistry::class)->set('player.hls_max_errors', 2, null);
        self::assertSame(2, $this->json('GET', '/player/'.$id.'.json', null, self::HOST)['hls']['max_errors']);
        try {
            $this->service(SettingsRegistry::class)->set('player.hls_max_errors', 0, null);
            self::fail('0 Fehler wurde angenommen.');
        } catch (\App\Settings\Application\SettingValidationError $e) {
            self::assertSame('Der Wert für „Fehler bis zum Wechsel von HLS auf Icecast“ muss zwischen 1 und 50 Fehler liegen.', $e->getMessage());
        }

        // Schaltet der Sender HLS aus, spielt der Player seinen Stream; die Wahl bleibt gespeichert.
        $this->login($this->em()->getRepository(\App\Accounts\Domain\User::class)->findOneBy([]) ?? self::fail('Konto fehlt'));
        $this->json('PATCH', '/api/stations/visador', ['hls_enabled' => false]);
        $this->client->request('GET', '/api/logout');
        $body = $this->json('GET', '/player/'.$id.'.json', null, self::HOST);
        self::assertNull($body['hls']);
        self::assertTrue($body['options']['hls']);
    }

    public function testHlsScriptIsServedWithItsVersion(): void
    {
        $this->createPlayer();
        $version = trim((string) $this->json('GET', '/api/meta')['version']);
        $this->client->request('GET', '/player/hls-'.$version.'.js', [], [], ['HTTP_HOST' => 'visador.listen.radio.localhost']);
        $this->assertStatus(200);
        self::assertSame((string) file_get_contents(__DIR__.'/../Fixtures/player-hls.js'), (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('immutable', (string) $this->header('Cache-Control'));
        self::assertSame('*', $this->header('Access-Control-Allow-Origin'));
        self::assertStringStartsWith('text/javascript', (string) $this->header('Content-Type'));

        $this->client->request('GET', '/player/hls-0.0.1.js', [], [], ['HTTP_HOST' => 'visador.listen.radio.localhost']);
        $this->assertStatus(404);
        self::assertStringContainsString('Das Stück für HLS in Version 0.0.1 gibt es hier nicht mehr', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $this->header('Cache-Control'));
    }

    public function testTimingFollowsSettings(): void
    {
        $id = $this->createPlayer();
        $this->service(SettingsRegistry::class)->set('player.decode_retries', 1, null);
        $this->service(SettingsRegistry::class)->set('player.retry_delays', ['3', '7'], null);
        $this->service(SettingsRegistry::class)->set('player.poll_seconds', 30, null);
        $body = $this->json('GET', '/player/'.$id.'.json', null, self::HOST);
        self::assertSame([3, 7], $body['timing']['retry_delays']);
        self::assertSame(1, $body['timing']['decode_retries']);
        self::assertSame(30, $body['timing']['poll_seconds']);
    }

    public function testUnknownOrDisabledPlayer404(): void
    {
        $id = $this->createPlayer();
        foreach (['/player/00000000-0000-7000-8000-000000000000.json', '/player/kaputt.json'] as $path) {
            $body = $this->json('GET', $path, null, self::HOST);
            $this->assertStatus(404);
            self::assertSame('player_not_found', $body['error']['code']);
            self::assertSame('Diesen Player gibt es nicht mehr. Bitte den Einbettungscode im Baukasten neu kopieren.', $body['error']['message']);
            self::assertSame('*', $this->header('Access-Control-Allow-Origin'));
        }

        $this->createStation('luebeck', 'Radio Lübeck');
        $this->json('GET', '/player/'.$id.'.json', null, ['Host' => 'luebeck.listen.radio.localhost']);
        $this->assertStatus(404, 'Player eines anderen Senders');

        $this->login($this->createUser('zwei@example.org'));
        $this->json('PATCH', '/api/stations/visador/players/'.$id, ['enabled' => false]);
        $this->json('GET', '/player/'.$id.'.json', null, self::HOST);
        $this->assertStatus(404, 'Abgeschalteter Player');
    }

    public function testForeignHostIsRejected(): void
    {
        $id = $this->createPlayer();
        $body = $this->json('GET', '/player/'.$id.'.json', null, ['Host' => 'radio.localhost']);
        $this->assertStatus(404);
        self::assertSame('station_not_found', $body['error']['code']);
    }

    /** Issue 201: Eine Domain gilt erst, wenn DNS, Zertifikat und Inhaberschaft geprüft sind, wie im Proxy. */
    public function testOwnDomainNeedsEveryCheck(): void
    {
        $this->createPlayer();
        $this->addDomain(false);
        $this->json('GET', '/now-playing.json', null, ['Host' => 'radio.visador.example']);
        $this->assertStatus(404);
        $host = $this->em()->getRepository(CustomHost::class)->findOneBy(['host' => 'radio.visador.example']);
        self::assertInstanceOf(CustomHost::class, $host);
        $host->recordOwnershipCheck(true, 'ok');
        $this->em()->flush();
        $this->json('GET', '/now-playing.json', null, ['Host' => 'radio.visador.example']);
        $this->assertStatus(200);
    }

    /** Issue 201: Zwei Player mit gleichem Zuschnitt teilten sich die Antwort, auch mit verschiedenen Domains. */
    public function testLogoAddressBelongsToTheDomainOfThePlayer(): void
    {
        $plain = $this->createPlayer(['stream' => 'mp3']);
        $this->addDomain(true);
        $this->login($this->createUser('zweite@example.org'));
        $own = $this->json('POST', '/api/stations/visador/players', ['name' => 'Eigene Domain', 'src' => 'eigen', 'options' => ['stream' => 'mp3', 'host' => 'radio.visador.example']])['id'];
        $this->assertStatus(201);
        $branding = new StationBranding($this->visador(), new \DateTimeImmutable());
        $branding->setLogo('<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/svg+xml', new \DateTimeImmutable());
        $this->em()->persist($branding);
        $this->em()->flush();

        $first = $this->json('GET', '/now-playing.json?player='.$plain, null, self::HOST);
        $second = $this->json('GET', '/now-playing.json?player='.$own, null, self::HOST);
        self::assertSame('https://visador.listen.radio.localhost/player/logo', $first['station']['logo_url']);
        self::assertSame('https://radio.visador.example/player/logo', $second['station']['logo_url']);
    }

    private function visador(): Station
    {
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);

        return $station;
    }

    private function addDomain(bool $owned): void
    {
        $host = new CustomHost($this->visador(), 'radio.visador.example');
        $host->recordDnsCheck(true, 'ok', new \DateTimeImmutable());
        $host->recordTlsCheck(true, 'ok');
        $host->recordOwnershipCheck($owned, 'geprüft');
        $this->em()->persist($host);
        $this->em()->flush();
    }

    public function testScriptAndPinnedScript(): void
    {
        $this->createPlayer();
        $this->client->request('GET', '/player.js', [], [], ['HTTP_HOST' => 'visador.listen.radio.localhost']);
        $this->assertStatus(200);
        self::assertStringContainsString('radio-player', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('max-age=300', (string) $this->header('Cache-Control'));
        self::assertSame('*', $this->header('Access-Control-Allow-Origin'));

        $version = trim((string) $this->json('GET', '/api/meta')['version']);
        $this->client->request('GET', '/player-'.$version.'.js', [], [], ['HTTP_HOST' => 'visador.listen.radio.localhost']);
        $this->assertStatus(200);
        self::assertStringContainsString('immutable', (string) $this->header('Cache-Control'));

        $this->client->request('GET', '/player-0.0.1.js', [], [], ['HTTP_HOST' => 'visador.listen.radio.localhost']);
        $this->assertStatus(404);
        self::assertStringContainsString('Einbettungscode im Baukasten neu', (string) $this->client->getResponse()->getContent());
    }

    public function testPopupHtml(): void
    {
        $id = $this->createPlayer();
        $this->client->request('GET', '/player/'.$id, [], [], ['HTTP_HOST' => 'visador.listen.radio.localhost']);
        $this->assertStatus(200);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-form="popup"', $html);
        self::assertStringContainsString('<title>Visador Radio · Radio hören</title>', $html);
        self::assertMatchesRegularExpression('~<script src="/player-[0-9a-z.]+\.js" defer>~', $html);
        // HLS im Popup: Segmente kommen von den Edge-Servern (connect-src), hls.js spielt über eine blob-Adresse.
        $csp = (string) $this->header('Content-Security-Policy');
        self::assertStringContainsString("media-src * blob:", $csp);
        self::assertStringContainsString("connect-src 'self' https:", $csp);
    }

    public function testNowPlayingUsesPlayerOptions(): void
    {
        $id = $this->createPlayer(['stream' => 'mp3', 'history_length' => 1, 'listeners' => true]);
        $station = $this->em()->getRepository(\App\Stations\Domain\Station::class)->findOneBy(['slug' => 'visador']);
        self::assertNotNull($station);
        $first = new TrackPlay($station, new \DateTimeImmutable('-10 minutes'), 'A - Eins', 'A', 'Eins', []);
        $first->end(new \DateTimeImmutable('-6 minutes'));
        $second = new TrackPlay($station, new \DateTimeImmutable('-6 minutes'), 'B - Zwei', 'B', 'Zwei', []);
        $second->end(new \DateTimeImmutable('-3 minutes'));
        $this->em()->persist($first);
        $this->em()->persist($second);
        $this->em()->persist(new TrackPlay($station, new \DateTimeImmutable('-3 minutes'), 'C - Drei', 'C', 'Drei', []));
        $this->em()->flush();

        $body = $this->json('GET', '/now-playing.json?player='.$id, null, self::HOST);
        $this->assertStatus(200);
        self::assertSame('Drei', $body['track']['title']);
        self::assertSame(['Zwei'], array_column($body['history'], 'title'));
        self::assertSame(0, $body['listeners']);
        self::assertSame('Visador Radio', $body['station']['name']);
        self::assertArrayNotHasKey('has_logo', $body['station']);
        self::assertSame('*', $this->header('Access-Control-Allow-Origin'));
    }

    public function testLevelsAreNotCachedByBrowsers(): void
    {
        $this->createPlayer();
        $body = $this->json('GET', '/now-playing/levels.json', null, self::HOST);
        $this->assertStatus(200);
        self::assertArrayHasKey('peak', $body);
        self::assertStringContainsString('no-store', (string) $this->header('Cache-Control'));
    }

    public function testTitleAndLevelsTellTheBalancerHowLongAnAnswerHolds(): void
    {
        $this->createPlayer();

        // Vorgaben: Titel 5 Sekunden, bei einem Ausfall von control 60 Sekunden weiter; Pegel 500 ms.
        $this->json('GET', '/now-playing.json', null, self::HOST);
        self::assertSame('ttl-ms=5000, stale-ms=60000', $this->header('X-Edge-Cache'));
        $this->json('GET', '/now-playing/levels.json', null, self::HOST);
        self::assertSame('ttl-ms=500', $this->header('X-Edge-Cache'));

        $settings = $this->service(SettingsRegistry::class);
        $settings->set('player.json_cache_seconds', 12, null);
        $settings->set('player.json_stale_seconds', 0, null);
        $settings->set('player.levels_cache_ms', 250, null);
        $this->json('GET', '/now-playing.json', null, self::HOST);
        self::assertSame('ttl-ms=12000, stale-ms=0', $this->header('X-Edge-Cache'));
        $this->json('GET', '/now-playing/levels.json', null, self::HOST);
        self::assertSame('ttl-ms=250', $this->header('X-Edge-Cache'));

        // Ohne Zwischenspeicher nennt control keine Frist: Der Verteiler fragt dann jedes Mal.
        $settings->set('player.json_cache_seconds', 0, null);
        $this->json('GET', '/now-playing.json', null, self::HOST);
        self::assertNull($this->header('X-Edge-Cache'));

        // Einstellungen eines Players bleiben bei control und tragen keine Frist für den Verteiler.
        $settings->set('player.json_cache_seconds', 5, null);
        $this->json('GET', '/player/logo', null, self::HOST);
        self::assertNull($this->header('X-Edge-Cache'));
    }

    public function testPlayerPathsReachableDuringSetup(): void
    {
        $paths = $this->service(SettingsRegistry::class)->list('setup.exempt_paths');
        self::assertContains('/player', $paths);
        self::assertContains('/now-playing', $paths);
    }
}
