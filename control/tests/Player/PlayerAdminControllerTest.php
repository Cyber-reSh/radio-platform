<?php

declare(strict_types=1);

namespace App\Tests\Player;

use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;

final class PlayerAdminControllerTest extends ApiTestCase
{
    public function testCreateListPatchDelete(): void
    {
        $this->login($this->createUser());
        $this->createStation();

        $created = $this->json('POST', '/api/stations/visador/players', ['name' => 'Seitenleiste HL-Sports', 'options' => ['stream' => 'aac-high']]);
        $this->assertStatus(201);
        self::assertMatchesRegularExpression('~^player-[a-z0-9]{6}$~', $created['src']);
        self::assertSame('glass', $created['options']['style']);
        self::assertTrue($created['options']['cover']);
        self::assertTrue($created['enabled']);

        $this->json('POST', '/api/stations/visador/players', ['name' => 'Zweiter', 'src' => $created['src'], 'options' => ['stream' => 'mp3']]);
        $body = $this->json('POST', '/api/stations/visador/players', ['name' => 'Zweiter', 'src' => $created['src'], 'options' => ['stream' => 'mp3']]);
        $this->assertStatus(422);
        self::assertSame('src_taken', $body['error']['code']);

        $patched = $this->json('PATCH', '/api/stations/visador/players/'.$created['id'], ['options' => ['cover' => false]]);
        $this->assertStatus(200);
        self::assertFalse($patched['options']['cover']);
        self::assertSame('aac-high', $patched['options']['stream']);
        self::assertSame('Seitenleiste HL-Sports', $patched['name']);

        $list = $this->json('GET', '/api/stations/visador/players')['players'];
        self::assertCount(1, $list);

        $this->json('DELETE', '/api/stations/visador/players/'.$created['id']);
        $this->assertStatus(204);
        self::assertCount(0, $this->json('GET', '/api/stations/visador/players')['players']);
    }

    public function testListCarriesEmbedDetailsForTheBuilder(): void
    {
        $user = $this->createUser();
        $this->login($user);
        $this->createStation();

        $body = $this->json('GET', '/api/stations/visador/players');
        $this->assertStatus(200);
        self::assertSame('https://visador.listen.radio.localhost', $body['embed']['base_url']);
        self::assertSame([], $body['embed']['hosts']);
        self::assertMatchesRegularExpression('~^sha384-~', (string) $body['embed']['integrity']);
        self::assertNotSame('', $body['embed']['version']);
        self::assertSame('glass', $body['defaults']['style']);
        self::assertSame(20, $body['limits']['history_max']);

        $this->service(SettingsRegistry::class)->set('player.history_max', 8, $user);
        self::assertSame(8, $this->json('GET', '/api/stations/visador/players')['limits']['history_max']);
    }

    public function testPlayerOfOtherStationIsNotFound(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->createStation('luebeck', 'Radio Lübeck');
        $created = $this->json('POST', '/api/stations/luebeck/players', ['name' => 'Karte', 'options' => ['stream' => 'mp3']]);
        $body = $this->json('PATCH', '/api/stations/visador/players/'.$created['id'], ['name' => 'Fremd']);
        $this->assertStatus(404);
        self::assertStringContainsString('Player', $body['error']['message']);
    }

    public function testStreamMustBelongToStation(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $body = $this->json('POST', '/api/stations/visador/players', ['name' => 'Karte', 'options' => ['stream' => 'gibtsnicht']]);
        $this->assertStatus(422);
        self::assertSame('Den Stream „gibtsnicht“ gibt es bei diesem Sender nicht. Wähle einen Stream aus der Liste.', $body['error']['message']);
    }

    public function testLimitPerStation(): void
    {
        $this->login($user = $this->createUser());
        $this->createStation();
        $this->service(SettingsRegistry::class)->set('player.max_per_station', 1, $user);
        $this->json('POST', '/api/stations/visador/players', ['name' => 'Eins', 'options' => ['stream' => 'mp3']]);
        $this->assertStatus(201);
        $body = $this->json('POST', '/api/stations/visador/players', ['name' => 'Zwei', 'options' => ['stream' => 'mp3']]);
        $this->assertStatus(422);
        self::assertSame('player_limit', $body['error']['code']);
        self::assertStringContainsString('1 Player', $body['error']['message']);
    }

    public function testSrcMustMatchPattern(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $body = $this->json('POST', '/api/stations/visador/players', ['name' => 'Karte', 'src' => 'Mit Leerzeichen', 'options' => ['stream' => 'mp3']]);
        $this->assertStatus(422);
        self::assertStringContainsString('Kleinbuchstaben', $body['error']['message']);
    }
}
