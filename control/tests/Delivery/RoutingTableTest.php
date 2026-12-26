<?php

declare(strict_types=1);

namespace App\Tests\Delivery;

use App\Delivery\Domain\CustomHost;
use App\Delivery\Domain\HostAlias;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;

final class RoutingTableTest extends ApiTestCase
{
    private const BALANCER = ['Authorization' => 'Bearer dev-balancer-token'];

    public function testRoutingTableListsEnabledStreams(): void
    {
        $station = $this->createStation('visador');
        $this->createStation('wismar', 'wismar.fm');
        $mp3 = $station->stream('mp3');
        self::assertNotNull($mp3);
        $custom = new CustomHost($station, 'listen.visador.example');
        $custom->recordOwnershipCheck(true, 'belegt');
        $this->em()->persist($custom);
        $this->em()->persist(new HostAlias($station, 'LISTEN.Visador.Example.', 8040, '/visador.mp3', HostAlias::KIND_STREAM, $mp3, null));
        $this->em()->persist(new HostAlias($station, null, 8040, '/7.html', HostAlias::KIND_STATUS, null, 'shoutcast-7'));
        $this->em()->flush();

        $body = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        $this->assertStatus(200);
        self::assertSame('https://origin.radio.localhost', $body['origin_url']);
        self::assertSame('stream.radio.localhost', $body['platform_host']);
        self::assertContains(['station' => 'visador', 'stream' => 'mp3', 'mount' => '/visador/mp3', 'mode' => 'redirect', 'name' => 'Visador Radio', 'content_type' => 'audio/mpeg', 'shoutcast' => false], $body['streams']);
        self::assertCount(6, $body['streams']);
        self::assertSame([['host' => 'listen.visador.example', 'station' => 'visador']], $body['hosts']);
        self::assertContains(['host' => 'listen.visador.example', 'port' => 8040, 'path' => '/visador.mp3', 'target' => ['kind' => 'stream', 'station' => 'visador', 'stream' => 'mp3']], $body['aliases']);
        self::assertContains(['host' => null, 'port' => 8040, 'path' => '/7.html', 'target' => ['kind' => 'status', 'station' => 'visador', 'format' => 'shoutcast-7']], $body['aliases']);
        self::assertSame(64, \strlen($body['version']));
    }

    public function testRoutingTableCarriesStationHostsAndShoutcast(): void
    {
        $station = $this->createStation('visador');
        $pull = $this->createStation('wismar', 'wismar.fm');
        $pull->configureSource(Station::SOURCE_PULL, 'icecast', 'https://quelle.example/live');
        $station->stream('mp3')?->setShoutcast(true);
        $this->em()->flush();

        $body = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        // .env.test setzt OUT_DOMAIN abweichend von der Vorgabe out.<domain>.
        self::assertSame('listen.radio.localhost', $body['out_domain']);
        self::assertSame(['in.radio.localhost', 'in-legacy.radio.localhost'], $body['ingest_domains']);
        // Nur Sender, die selbst senden, bekommen die Zuspielung; der abholende Sender fehlt.
        self::assertSame([['station' => 'visador', 'port' => $station->harborPort(), 'plain' => false]], $body['ingest'], 'Neue Sender nehmen die Zuspielung nur mit TLS an (Issue 57).');
        $flags = [];
        foreach ($body['streams'] as $s) {
            $flags[$s['station'].'/'.$s['stream']] = $s['shoutcast'];
        }
        self::assertTrue($flags['visador/mp3']);
        self::assertFalse($flags['visador/aac-high']);
    }

    public function testRoutingListsVariants(): void
    {
        $this->createStation('visador');
        $this->createStation('wismar', 'wismar.fm');
        $before = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        self::assertSame([], $before['hls'], 'Ohne HLS bleibt die Liste leer.');

        // Nach einem Abruf beginnt der Kernel neu; der Sender kommt deshalb frisch aus der Datenbank.
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        $station->setHlsEnabled(true);
        $this->em()->flush();
        $body = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        $this->assertStatus(200);
        self::assertSame([[
            'station' => 'visador',
            'variants' => [
                ['variant' => 'he-aac-48', 'codec' => 'mp4a.40.5', 'bandwidth' => 48000],
                ['variant' => 'aac-96', 'codec' => 'mp4a.40.2', 'bandwidth' => 96000],
                ['variant' => 'aac-192', 'codec' => 'mp4a.40.2', 'bandwidth' => 192000],
            ],
        ]], $body['hls']);
        self::assertNotSame($before['version'], $body['version']);
        self::assertSame(['link_ttl_seconds' => 120, 'segment_seconds' => 4, 'playlist_segments' => 6], $body['hls_settings']);

        $settings = $this->service(\App\Settings\Application\SettingsRegistry::class);
        $settings->set('hls.link_ttl_seconds', 30, null);
        $settings->set('hls.segment_seconds', 6, null);
        $settings->set('hls.playlist_segments', 10, null);
        $timed = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        self::assertSame(['link_ttl_seconds' => 30, 'segment_seconds' => 6, 'playlist_segments' => 10], $timed['hls_settings']);
        self::assertNotSame($body['version'], $timed['version']);
        foreach ([29, 3601] as $outside) {
            try {
                $settings->set('hls.link_ttl_seconds', $outside, null);
                self::fail(sprintf('hls.link_ttl_seconds nahm %d an.', $outside));
            } catch (\App\Settings\Application\SettingValidationError $error) {
                self::assertSame('Der Wert für „Gültigkeit der HLS-Links“ muss zwischen 30 und 3600 Sekunden liegen.', $error->getMessage());
            }
        }

        $this->service(\App\Settings\Application\SettingsRegistry::class)->set('hls.audio_ladder', ['aac:128', 'he-aac:32'], null);
        $changed = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        self::assertSame([['variant' => 'aac-128', 'codec' => 'mp4a.40.2', 'bandwidth' => 128000], ['variant' => 'he-aac-32', 'codec' => 'mp4a.40.5', 'bandwidth' => 32000]], $changed['hls'][0]['variants'], 'Die Reihenfolge der Einstellung bleibt.');
        self::assertNotSame($timed['version'], $changed['version']);

        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        self::assertTrue($station->isHlsEnabled());
        $station->setEnabled(false);
        $this->em()->flush();
        self::assertSame([], $this->json('GET', '/api/internal/routing', null, self::BALANCER)['hls'], 'Ein abgeschalteter Sender liefert kein HLS.');
    }

    public function testRoutingListsStationsWithVideo(): void
    {
        $this->createStation('visador');
        $this->createStation('wismar', 'wismar.fm');
        $this->createStation('radi8', 'radi8.example');
        $before = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        self::assertSame([], $before['video'], 'Ohne eingeschaltetes Video bleibt die Liste leer.');

        $now = new \DateTimeImmutable('2026-12-25T10:00:00Z');
        foreach (['wismar' => true, 'visador' => true, 'radi8' => false] as $slug => $enabled) {
            $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => $slug]);
            self::assertInstanceOf(Station::class, $station);
            $channel = new \App\Video\Domain\VideoChannel($station, $now);
            $channel->setEnabled($enabled, $now);
            $this->em()->persist($channel);
        }
        $this->em()->flush();
        $body = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        $this->assertStatus(200);
        self::assertSame(['visador', 'wismar'], $body['video'], 'Nur Sender mit eingeschaltetem Video, nach Kürzel sortiert.');
        self::assertNotSame($before['version'], $body['version']);

        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        $station->setEnabled(false);
        $this->em()->flush();
        $off = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        self::assertSame(['wismar'], $off['video'], 'Ein abgeschalteter Sender liefert kein Video.');
        self::assertNotSame($body['version'], $off['version']);
    }

    public function testRoutingRequiresBalancerToken(): void
    {
        $this->json('GET', '/api/internal/routing');
        $this->assertStatus(401);
        $body = $this->json('GET', '/api/internal/routing', null, ['Authorization' => 'Bearer dev-encoder-token']);
        $this->assertStatus(403);
        self::assertStringContainsString('INTERNAL_TOKEN_BALANCER', $body['error']['message']);
    }

    public function testVersionChangesWhenStreamIsDisabled(): void
    {
        $this->createStation('visador');
        $before = $this->json('GET', '/api/internal/routing', null, self::BALANCER)['version'];
        self::assertSame($before, $this->json('GET', '/api/internal/routing', null, self::BALANCER)['version']);

        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        $station->stream('aac-low')?->setEnabled(false);
        $this->em()->flush();
        $after = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        self::assertNotSame($before, $after['version']);
        self::assertNotContains('aac-low', array_column(array_filter($after['streams'], static fn (array $s) => $s['station'] === 'visador'), 'stream'));
    }

    public function testDisabledStationIsLeftOut(): void
    {
        $station = $this->createStation('visador');
        $station->setEnabled(false);
        $custom = new CustomHost($station, 'listen.visador.example');
        $custom->recordOwnershipCheck(true, 'belegt');
        $this->em()->persist($custom);
        $this->em()->flush();

        $body = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        self::assertSame([], $body['streams']);
        self::assertSame([], $body['hosts']);
    }
}
