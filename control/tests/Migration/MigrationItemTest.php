<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Accounts\Domain\Membership;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;

final class MigrationItemTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createStation('visador');
        $this->login($this->createUser());
    }

    public function testMigrationItemCanBeMarkedSwitched(): void
    {
        $item = $this->json('POST', '/api/stations/visador/migration-items', ['label' => 'radio.de', 'url' => 'https://www.radio.de/s/visador', 'kind' => 'directory', 'note' => 'Formular beim Support']);
        $this->assertStatus(201);
        self::assertFalse($item['switched']);
        self::assertSame('Verzeichnis', $item['kind_label']);

        $this->json('POST', '/api/stations/visador/migration-items', ['label' => 'Website', 'kind' => 'website']);
        $updated = $this->json('PATCH', '/api/stations/visador/migration-items/'.$item['id'], ['switched' => true]);
        $this->assertStatus(200);
        self::assertTrue($updated['switched']);
        self::assertNotNull($updated['switched_at']);
        self::assertSame('Formular beim Support', $updated['note']);

        $list = $this->json('GET', '/api/stations/visador/migration-items');
        self::assertSame(['total' => 2, 'switched' => 1], $list['summary']);
        self::assertSame('Website', $list['items'][0]['label'], 'Offene Einträge stehen oben.');

        $reopened = $this->json('PATCH', '/api/stations/visador/migration-items/'.$item['id'], ['switched' => false]);
        self::assertNull($reopened['switched_at']);
    }

    public function testInvalidAddressIsExplained(): void
    {
        $body = $this->json('POST', '/api/stations/visador/migration-items', ['label' => 'App', 'url' => 'www.visador.example/app', 'kind' => 'app']);
        $this->assertStatus(422);
        self::assertStringContainsString('mit http:// oder https://', $body['error']['message']);
        $body = $this->json('POST', '/api/stations/visador/migration-items', ['label' => 'App', 'kind' => 'radio']);
        $this->assertStatus(422);
    }

    public function testTeamMemberSeesButCannotChangeTheList(): void
    {
        $item = $this->json('POST', '/api/stations/visador/migration-items', ['label' => 'TuneIn', 'kind' => 'directory']);
        $team = $this->createUser('team@example.org', false);
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertNotNull($station);
        $this->addMember($team, $station, Membership::ROLE_STATION_TEAM);
        $this->login($team);

        $this->json('GET', '/api/stations/visador/migration-items');
        $this->assertStatus(200);
        $this->json('PATCH', '/api/stations/visador/migration-items/'.$item['id'], ['switched' => true]);
        $this->assertStatus(403);
        $this->json('DELETE', '/api/stations/visador/migration-items/'.$item['id']);
        $this->assertStatus(403);
    }
}
