<?php

declare(strict_types=1);

namespace App\Tests\Stations;

use App\Accounts\Domain\Membership;
use App\Delivery\Application\RoutingTable;
use App\Shared\Domain\AuditEvent;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;

/** Reservequelle: zweiter Zugang oder zweite Adresse, die bei einem Ausfall der Zuspielung übernimmt (Issue 176). */
final class ReserveSourceTest extends ApiTestCase
{
    public function testStationHasNoReserveByDefault(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $detail = $this->json('GET', '/api/stations/visador');
        self::assertSame('off', $detail['reserve_mode']);
        self::assertNull($detail['reserve_pull_url']);
        self::assertNull($this->json('GET', '/api/stations/visador/connection')['reserve']);
    }

    public function testPushReserveGetsItsOwnAccess(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $detail = $this->json('PATCH', '/api/stations/visador', ['reserve_mode' => 'push']);
        $this->assertStatus(200);
        self::assertSame('push', $detail['reserve_mode']);
        $connection = $this->json('GET', '/api/stations/visador/connection');
        self::assertSame('/reserve', $connection['reserve']['mount']);
        self::assertSame('source', $connection['reserve']['user']);
        self::assertSame(32, \strlen($connection['reserve']['password']));
        self::assertNotSame($connection['password'], $connection['reserve']['password'], 'Der Zugang der Zuspielung bleibt geheim, wenn jemand nur die Reserve betreut.');

        // Aus- und wieder einschalten behält den Zugang; das Sendeprogramm der Reserve braucht keine neuen Daten.
        $this->json('PATCH', '/api/stations/visador', ['reserve_mode' => 'off']);
        $without = $this->json('GET', '/api/stations/visador/connection');
        self::assertNull($without['reserve']);
        $this->json('PATCH', '/api/stations/visador', ['reserve_mode' => 'push']);
        $again = $this->json('GET', '/api/stations/visador/connection');
        self::assertSame($connection['reserve']['password'], $again['reserve']['password']);

        $new = $this->json('POST', '/api/stations/visador/reserve-password');
        $this->assertStatus(200);
        self::assertNotSame($connection['reserve']['password'], $new['password']);
        $after = $this->json('GET', '/api/stations/visador/connection');
        self::assertSame($new['password'], $after['reserve']['password']);
        self::assertSame($connection['password'], $after['password'], 'Der Zugang der Zuspielung bleibt unverändert.');
        self::assertNotNull($this->em()->getRepository(AuditEvent::class)->findOneBy(['action' => 'station.reserve_password_changed']));
    }

    public function testPasswordNeedsAPushReserve(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $body = $this->json('POST', '/api/stations/visador/reserve-password');
        $this->assertStatus(409);
        self::assertStringContainsString('Reiter „Zuspielung“', $body['error']['message']);
    }

    public function testPullReserveNeedsAPublicAddress(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $body = $this->json('PATCH', '/api/stations/visador', ['reserve_mode' => 'pull']);
        $this->assertStatus(422);
        self::assertArrayHasKey('reserve_pull_url', $body['error']['fields']);
        self::assertStringContainsString('http://', $body['error']['message']);

        $body = $this->json('PATCH', '/api/stations/visador', ['reserve_mode' => 'pull', 'reserve_pull_url' => 'http://control:8080/']);
        $this->assertStatus(422);
        self::assertStringContainsString('internes Netz', $body['error']['message']);

        $detail = $this->json('PATCH', '/api/stations/visador', ['reserve_mode' => 'pull', 'reserve_pull_url' => 'https://example.org/reserve.mp3']);
        $this->assertStatus(200);
        self::assertSame('https://example.org/reserve.mp3', $detail['reserve_pull_url']);
        self::assertNull($this->json('GET', '/api/stations/visador/connection')['reserve'], 'Eine abgeholte Reserve hat keinen Zugang.');
        $event = $this->em()->getRepository(AuditEvent::class)->findOneBy(['action' => 'station.updated']);
        self::assertSame(['fields' => ['reserve']], $event?->data());
    }

    /** Der eigene Stream käme bei einem Ausfall mit dem zurück, was der Sender selbst gerade ausgibt. */
    public function testOwnStreamIsRefusedAsReserve(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        foreach (['https://visador.listen.radio.localhost/mp3', 'http://VISADOR.listen.radio.localhost/aac-low?src=web', 'https://stream.radio.localhost/visador/mp3'] as $url) {
            $body = $this->json('PATCH', '/api/stations/visador', ['reserve_mode' => 'pull', 'reserve_pull_url' => $url]);
            $this->assertStatus(422);
            self::assertStringContainsString('eigene Stream dieses Senders', $body['error']['message'], $url);
        }
    }

    public function testOnlyTheStationAdminChangesTheReserve(): void
    {
        $this->createUser();
        $team = $this->createUser('team@example.org', false);
        $this->addMember($team, $this->createStation(), Membership::ROLE_STATION_TEAM);
        $this->login($team);
        $this->json('PATCH', '/api/stations/visador', ['reserve_mode' => 'push']);
        $this->assertStatus(403);
        $this->json('POST', '/api/stations/visador/reserve-password');
        $this->assertStatus(403);
    }

    /** Eine abgeholte Zuspielung mit Reserve als Zugang braucht den Weg über den Verteiler trotzdem. */
    public function testPushReserveOpensTheIngestRoute(): void
    {
        $station = $this->createStation();
        $station->configureSource(Station::SOURCE_PULL, Station::PROTOCOL_ICECAST, 'https://example.org/live.mp3');
        $this->em()->flush();
        self::assertSame([], $this->service(RoutingTable::class)->build()['ingest']);

        $station->configureReserve(Station::RESERVE_PULL, 'https://example.org/reserve.mp3');
        $this->em()->flush();
        self::assertSame([], $this->service(RoutingTable::class)->build()['ingest']);

        $station->configureReserve(Station::RESERVE_PUSH, null);
        $this->em()->flush();
        self::assertSame([['station' => 'visador', 'port' => $station->harborPort(), 'plain' => false]], $this->service(RoutingTable::class)->build()['ingest']);
    }
}
