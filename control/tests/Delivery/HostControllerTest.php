<?php

declare(strict_types=1);

namespace App\Tests\Delivery;

use App\Accounts\Domain\Membership;
use App\Delivery\Domain\CustomHost;
use App\Delivery\Infrastructure\RecheckDnsHandler;
use App\Delivery\Infrastructure\RecheckDnsMessage;
use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeDnsResolver;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class HostControllerTest extends ApiTestCase
{
    private const TRAEFIK = ['Authorization' => 'Bearer dev-traefik-token'];
    private const BALANCER = ['Authorization' => 'Bearer dev-balancer-token'];

    protected function setUp(): void
    {
        parent::setUp();
        FakeDnsResolver::reset();
        $this->createStation('visador');
        $this->createStation('wismar', 'wismar.fm');
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testCustomHostAppearsInRoutingAndTraefikConfig(): void
    {
        FakeDnsResolver::cname('listen.visador.example', 'stream.radio.localhost');
        $this->login($this->createUser());

        $host = $this->json('POST', '/api/stations/visador/hosts', ['host' => 'Listen.Visador.Example']);
        $this->assertStatus(201);
        self::assertSame('listen.visador.example', $host['host']);
        self::assertTrue($host['dns_ok']);
        self::assertSame('listen.visador.example zeigt per CNAME auf stream.radio.localhost.', $host['dns_message']);

        $this->json('POST', '/api/stations/visador/aliases', ['host' => 'listen.visador.example', 'port' => 8040, 'path' => '/visador.mp3/', 'target_kind' => 'stream', 'stream' => 'mp3']);
        $this->assertStatus(201);
        $this->json('POST', '/api/stations/visador/aliases', ['port' => 8000, 'path' => '/;', 'target_kind' => 'stream', 'stream' => 'aac-high']);
        $this->assertStatus(201);

        $routing = $this->json('GET', '/api/internal/routing', null, self::BALANCER);
        self::assertContains(['host' => 'listen.visador.example', 'station' => 'visador'], $routing['hosts']);
        self::assertContains(['host' => 'listen.visador.example', 'port' => 8040, 'path' => '/visador.mp3', 'target' => ['kind' => 'stream', 'station' => 'visador', 'stream' => 'mp3']], $routing['aliases']);
        self::assertContains(['host' => null, 'port' => 8000, 'path' => '/', 'target' => ['kind' => 'stream', 'station' => 'visador', 'stream' => 'aac-high']], $routing['aliases']);

        $traefik = $this->json('GET', '/api/internal/traefik', null, self::TRAEFIK);
        $this->assertStatus(200);
        self::assertSame([
            'custom-listen-visador-example-http' => ['rule' => 'Host(`listen.visador.example`)', 'entryPoints' => ['web'], 'service' => 'verteiler@file'],
            'custom-listen-visador-example-https' => ['rule' => 'Host(`listen.visador.example`)', 'entryPoints' => ['websecure', 'websecure-alt'], 'service' => 'verteiler@file', 'tls' => ['certResolver' => 'custom-domains']],
        ], $traefik['http']['routers']);
    }

    public function testTraefikConfigSkipsHostsWithoutDnsAndNeedsItsToken(): void
    {
        FakeDnsResolver::address('listen.wismar.example', ['198.51.100.7']);
        $this->login($this->createUser());
        $host = $this->json('POST', '/api/stations/wismar/hosts', ['host' => 'listen.wismar.example']);
        self::assertFalse($host['dns_ok']);
        self::assertStringContainsString('zeigt auf 198.51.100.7', $host['dns_message']);

        $this->client->request('GET', '/api/internal/traefik', [], [], ['HTTP_AUTHORIZATION' => self::TRAEFIK['Authorization']]);
        self::assertSame('{"http":{"routers":{}}}', $this->client->getResponse()->getContent());

        $body = $this->json('GET', '/api/internal/traefik', null, self::BALANCER);
        $this->assertStatus(403);
        self::assertStringContainsString('INTERNAL_TOKEN_TRAEFIK', $body['error']['message']);
    }

    public function testRecheckPicksUpFixedDnsAfterInterval(): void
    {
        $clock = new MockClock('2026-12-16 10:00:00', 'Europe/Berlin');
        Clock::set($clock);
        $this->service(SettingsRegistry::class)->set('delivery.dns_recheck_interval_seconds', 300, null);
        $this->login($this->createUser());
        $this->json('POST', '/api/stations/visador/hosts', ['host' => 'listen.visador.example']);
        FakeDnsResolver::cname('listen.visador.example', 'stream.radio.localhost');

        $handler = $this->service(RecheckDnsHandler::class);
        $clock->sleep(200);
        self::assertSame(0, $handler(new RecheckDnsMessage()), 'Vor Ablauf des Abstands wird nicht geprüft.');
        $clock->sleep(100);
        self::assertSame(1, $handler(new RecheckDnsMessage()));

        $host = $this->em()->getRepository(CustomHost::class)->findOneBy(['host' => 'listen.visador.example']);
        self::assertInstanceOf(CustomHost::class, $host);
        $this->em()->refresh($host);
        self::assertTrue($host->dnsOk());
    }

    public function testHostMustBeUniqueAcrossStations(): void
    {
        $this->login($this->createUser());
        $this->json('POST', '/api/stations/visador/hosts', ['host' => 'listen.visador.example']);
        $body = $this->json('POST', '/api/stations/wismar/hosts', ['host' => 'listen.visador.example']);
        $this->assertStatus(409);
        self::assertSame('listen.visador.example gehört schon zu „Visador Radio“. Eine Domain kann nur zu einem Sender gehören.', $body['error']['message']);
    }

    public function testHostRulesExplainTheMistake(): void
    {
        $this->login($this->createUser());
        $body = $this->json('POST', '/api/stations/visador/hosts', ['host' => 'https://listen.visador.example/visador.mp3']);
        $this->assertStatus(422);
        self::assertStringContainsString('ohne http://, Port und Pfad', $body['error']['message']);
        $body = $this->json('POST', '/api/stations/visador/hosts', ['host' => 'visador.radio.localhost']);
        $this->assertStatus(422);
        self::assertStringContainsString('liegt unter der Domain der Plattform', $body['error']['message']);
        $body = $this->json('POST', '/api/stations/visador/hosts', ['host' => 'nur_ein_name']);
        $this->assertStatus(422);
        self::assertStringContainsString('kein gültiger Domainname', $body['error']['message']);
    }

    public function testAliasMustBeUniqueAcrossStations(): void
    {
        $admin = $this->createUser('chefin@example.org', false);
        $this->addMember($admin, $this->station('wismar'), Membership::ROLE_STATION_ADMIN);
        $this->login($this->createUser());
        $this->json('POST', '/api/stations/visador/aliases', ['port' => 8040, 'path' => '/stream', 'target_kind' => 'stream', 'stream' => 'mp3']);
        $this->assertStatus(201);

        $body = $this->json('POST', '/api/stations/wismar/aliases', ['port' => 8040, 'path' => '/stream', 'target_kind' => 'stream', 'stream' => 'mp3']);
        $this->assertStatus(409);
        self::assertSame('Die bisherige Adresse *:8040/stream gehört schon zu „Visador Radio“. Jede Adresse kann nur zu einem Sender führen.', $body['error']['message']);

        $this->login($admin);
        $body = $this->json('POST', '/api/stations/wismar/aliases', ['port' => 8040, 'path' => '/stream/', 'target_kind' => 'stream', 'stream' => 'mp3']);
        $this->assertStatus(409);
        self::assertStringContainsString('gehört schon zu einem anderen Sender der Plattform', $body['error']['message']);
        self::assertStringNotContainsString('Visador', $body['error']['message']);
    }

    public function testAliasPortMustBeListedInLegacyPorts(): void
    {
        $this->login($this->createUser());
        $body = $this->json('POST', '/api/stations/visador/aliases', ['port' => 8010, 'path' => '/visador.mp3', 'target_kind' => 'stream', 'stream' => 'mp3']);
        $this->assertStatus(422);
        self::assertSame('Port 8010 ist auf dem Server nicht freigegeben. Trag ihn in LEGACY_LISTENER_PORTS ein und rolle neu aus.', $body['error']['message']);
    }

    public function testAliasHostMustBeOwnCustomHost(): void
    {
        $this->login($this->createUser());
        $this->json('POST', '/api/stations/wismar/hosts', ['host' => 'listen.wismar.example']);
        $body = $this->json('POST', '/api/stations/visador/aliases', ['host' => 'listen.wismar.example', 'path' => '/live', 'target_kind' => 'status', 'status_format' => 'shoutcast-7']);
        $this->assertStatus(422);
        self::assertStringContainsString('ist keine eigene Domain dieses Senders', $body['error']['message']);
    }

    public function testHostWithAliasesCannotBeDeleted(): void
    {
        $this->login($this->createUser());
        $host = $this->json('POST', '/api/stations/visador/hosts', ['host' => 'listen.visador.example']);
        $alias = $this->json('POST', '/api/stations/visador/aliases', ['host' => 'listen.visador.example', 'path' => '/visador.mp3', 'target_kind' => 'stream', 'stream' => 'mp3']);

        $body = $this->json('DELETE', '/api/stations/visador/hosts/'.$host['id']);
        $this->assertStatus(409);
        self::assertSame('Zu listen.visador.example gehören noch 1 bisherige Adressen. Entferne sie zuerst, dann die Domain.', $body['error']['message']);

        $this->json('DELETE', '/api/stations/visador/aliases/'.$alias['id']);
        $this->assertStatus(200);
        $this->json('DELETE', '/api/stations/visador/hosts/'.$host['id']);
        $this->assertStatus(200);
    }

    public function testTeamMemberSeesButCannotChangeHosts(): void
    {
        $this->login($this->createUser());
        $this->json('POST', '/api/stations/visador/hosts', ['host' => 'listen.visador.example']);
        $team = $this->createUser('team@example.org', false);
        $this->addMember($team, $this->station('visador'), Membership::ROLE_STATION_TEAM);
        $this->login($team);

        $list = $this->json('GET', '/api/stations/visador/hosts');
        $this->assertStatus(200);
        self::assertSame('listen.visador.example', $list['hosts'][0]['host']);
        self::assertSame([8040, 8000], $list['legacy_ports']);

        $body = $this->json('POST', '/api/stations/visador/hosts', ['host' => 'listen2.visador.example']);
        $this->assertStatus(403);
        self::assertStringContainsString('Sender-Admin', $body['error']['message']);
        $this->json('POST', '/api/stations/visador/aliases', ['port' => 8040, 'path' => '/x', 'target_kind' => 'stream', 'stream' => 'mp3']);
        $this->assertStatus(403);

        $this->json('GET', '/api/stations/wismar/hosts');
        $this->assertStatus(404);
    }

    private function station(string $slug): \App\Stations\Domain\Station
    {
        $station = $this->em()->getRepository(\App\Stations\Domain\Station::class)->findOneBy(['slug' => $slug]);
        self::assertNotNull($station);

        return $station;
    }
}
