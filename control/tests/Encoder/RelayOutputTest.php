<?php

declare(strict_types=1);

namespace App\Tests\Encoder;

use App\Encoder\Application\ScriptRenderer;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;

final class RelayOutputTest extends ApiTestCase
{
    public function testRelayIsCreatedRenderedAndPasswordNeverReturned(): void
    {
        $this->login($this->createUser());
        $this->createStation('visador');

        $body = $this->json('POST', '/api/stations/visador/relays', ['stream' => 'mp3', 'protocol' => 'shoutcast', 'host' => 'partner.example.org', 'port' => 8010, 'password' => 'partner-geheim', 'label' => 'Partner']);
        $this->assertStatus(201);
        self::assertArrayNotHasKey('password', $body);
        self::assertSame('partner.example.org', $body['host']);

        $list = $this->json('GET', '/api/stations/visador/relays');
        self::assertCount(1, $list['relays']);
        self::assertStringNotContainsString('partner-geheim', (string) $this->client->getResponse()->getContent());

        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        $script = $this->service(ScriptRenderer::class)->render($station);
        self::assertStringContainsString('output.shoutcast(', $script);
        self::assertStringContainsString('password="partner-geheim"', $script);

        $this->json('PATCH', '/api/stations/visador/relays/'.$body['id'], ['enabled' => false]);
        $this->assertStatus(200);
        self::assertStringNotContainsString('output.shoutcast(', $this->service(ScriptRenderer::class)->render($station));

        $this->json('DELETE', '/api/stations/visador/relays/'.$body['id']);
        $this->assertStatus(200);
        self::assertCount(0, $this->json('GET', '/api/stations/visador/relays')['relays']);
    }

    public function testIcecastRelayNeedsMountAndValidHost(): void
    {
        $this->login($this->createUser());
        $this->createStation('visador');

        $body = $this->json('POST', '/api/stations/visador/relays', ['stream' => 'aac-high', 'protocol' => 'icecast', 'host' => 'partner.example.org', 'port' => 8000, 'password' => 'x']);
        $this->assertStatus(422);
        self::assertStringContainsString('Mount', $body['error']['message']);

        $body = $this->json('POST', '/api/stations/visador/relays', ['stream' => 'aac-high', 'protocol' => 'icecast', 'host' => 'http://partner.example.org:8000', 'port' => 8000, 'mount' => '/live', 'password' => 'x']);
        $this->assertStatus(422);
        self::assertStringContainsString('ohne http://', $body['error']['message']);

        $body = $this->json('POST', '/api/stations/visador/relays', ['stream' => 'gibtsnicht', 'protocol' => 'icecast', 'host' => 'partner.example.org', 'port' => 8000, 'mount' => '/live', 'password' => 'x']);
        $this->assertStatus(422);
        self::assertStringContainsString('gibtsnicht', $body['error']['message']);
    }

    public function testOtherStationsRelayIsNotFound(): void
    {
        $this->login($this->createUser());
        $this->createStation('visador');
        $this->createStation('wismar', 'wismar.fm');
        $body = $this->json('POST', '/api/stations/visador/relays', ['stream' => 'mp3', 'protocol' => 'shoutcast', 'host' => '192.0.2.10', 'port' => 8010, 'password' => 'x']);
        $this->assertStatus(201);

        $this->json('PATCH', '/api/stations/wismar/relays/'.$body['id'], ['enabled' => false]);
        $this->assertStatus(404);
    }
}
