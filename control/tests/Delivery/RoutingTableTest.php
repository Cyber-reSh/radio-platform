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
        $this->em()->persist(new CustomHost($station, 'listen.visador.example'));
        $this->em()->persist(new HostAlias($station, 'LISTEN.Visador.Example.', 8040, '/visador.mp3', HostAlias::KIND_STREAM, $mp3, null));
        $this->em()->persist(new HostAlias($station, null, 8040, '/7.html', HostAlias::KIND_STATUS, null, 'shoutcast-7'));
        $this->em()->flush();

        $body = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        $this->assertStatus(200);
        self::assertSame('https://origin.radio.localhost', $body['origin_url']);
        self::assertSame('stream.radio.localhost', $body['platform_host']);
        self::assertContains(['station' => 'visador', 'stream' => 'mp3', 'mount' => '/visador/mp3', 'mode' => 'redirect', 'name' => 'Visador Radio', 'content_type' => 'audio/mpeg'], $body['streams']);
        self::assertCount(6, $body['streams']);
        self::assertSame([['host' => 'listen.visador.example', 'station' => 'visador']], $body['hosts']);
        self::assertContains(['host' => 'listen.visador.example', 'port' => 8040, 'path' => '/visador.mp3', 'target' => ['kind' => 'stream', 'station' => 'visador', 'stream' => 'mp3']], $body['aliases']);
        self::assertContains(['host' => null, 'port' => 8040, 'path' => '/7.html', 'target' => ['kind' => 'status', 'station' => 'visador', 'format' => 'shoutcast-7']], $body['aliases']);
        self::assertSame(64, \strlen($body['version']));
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
        $this->em()->persist(new CustomHost($station, 'listen.visador.example'));
        $this->em()->flush();

        $body = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        self::assertSame([], $body['streams']);
        self::assertSame([], $body['hosts']);
    }
}
