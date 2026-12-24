<?php

declare(strict_types=1);

namespace App\Tests\Player;

use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeDnsResolver;

/** Eingebettete Player spielen weiter, wenn ihre Domain oder ihr Stream wegfällt (Issue 192). */
final class PlayerTargetsTest extends ApiTestCase
{
    private const HOST = 'listen.visador.example';
    private const OUT = ['Host' => 'visador.listen.radio.localhost'];

    protected function setUp(): void
    {
        parent::setUp();
        FakeDnsResolver::reset();
        $this->service(SettingsRegistry::class)->set('player.cover_source', 'off', null);
        $this->login($this->createUser());
        $this->createStation();
    }

    public function testRemovingADomainNamesItsPlayersAndNeedsConfirmation(): void
    {
        $host = $this->readyHost();
        $player = $this->player('Seitenleiste', ['stream' => 'mp3', 'host' => self::HOST]);
        $this->player('Startseite', ['stream' => 'mp3']);

        self::assertSame(['Seitenleiste'], $this->json('GET', '/api/stations/visador/hosts')['hosts'][0]['players']);
        $body = $this->json('DELETE', '/api/stations/visador/hosts/'.$host);
        $this->assertStatus(409);
        self::assertSame('host_used_by_players', $body['error']['code']);
        self::assertSame(['Seitenleiste'], $body['error']['players']);
        self::assertStringContainsString('„Seitenleiste“', $body['error']['message']);
        self::assertStringContainsString('Einbettungscode', $body['error']['message']);
        self::assertCount(1, $this->json('GET', '/api/stations/visador/hosts')['hosts']);

        $this->json('DELETE', '/api/stations/visador/hosts/'.$host.'?confirm_players=1');
        $this->assertStatus(200);

        $config = $this->config($player);
        self::assertSame('https://visador.listen.radio.localhost', $config['base_url']);
        self::assertSame('https://visador.listen.radio.localhost/mp3?src=seitenleiste', $config['streams']['mp3']['url']);
        self::assertNull($config['options']['host']);
    }

    public function testPlayerWithRemovedDomainStaysEditable(): void
    {
        $host = $this->readyHost();
        $player = $this->player('Seitenleiste', ['stream' => 'mp3', 'host' => self::HOST]);
        $this->json('DELETE', '/api/stations/visador/hosts/'.$host.'?confirm_players=1');

        $body = $this->json('PATCH', '/api/stations/visador/players/'.$player, ['name' => 'Fußzeile', 'options' => ['cover' => false]]);
        $this->assertStatus(200);
        self::assertSame('Fußzeile', $body['name']);
        // Neu auswählen lässt sich die entfernte Domain nicht.
        $other = $this->player('Startseite', ['stream' => 'mp3']);
        $this->json('PATCH', '/api/stations/visador/players/'.$other, ['options' => ['host' => self::HOST]]);
        $this->assertStatus(422);
        $this->json('PATCH', '/api/stations/visador/players/'.$player, ['options' => ['host' => null]]);
        $this->assertStatus(200);
    }

    public function testDomainThatIsNotReachableFallsBackToTheListenerAddress(): void
    {
        $this->readyHost();
        $player = $this->player('Seitenleiste', ['stream' => 'mp3', 'host' => self::HOST]);
        self::assertSame('https://'.self::HOST, $this->config($player)['base_url']);
        $this->em()->getConnection()->executeStatement('UPDATE custom_hosts SET dns_ok = false');
        self::assertSame('https://visador.listen.radio.localhost', $this->config($player)['base_url']);
    }

    public function testSwitchingOffAStreamNamesItsPlayersAndNeedsConfirmation(): void
    {
        $player = $this->player('Seitenleiste', ['stream' => 'aac-high', 'fallback_stream' => 'mp3']);
        $this->player('Startseite', ['stream' => 'aac-low']);

        $streams = array_column($this->json('GET', '/api/stations/visador/streams')['streams'], 'players', 'template');
        self::assertSame(['Seitenleiste'], $streams['aac-high']);
        self::assertSame(['Seitenleiste'], $streams['mp3']);
        self::assertSame(['Startseite'], $streams['aac-low']);

        $body = $this->json('PATCH', '/api/stations/visador/streams/aac-high', ['enabled' => false]);
        $this->assertStatus(409);
        self::assertSame('stream_used_by_players', $body['error']['code']);
        self::assertSame(['Seitenleiste'], $body['error']['players']);
        self::assertStringContainsString('„Seitenleiste“', $body['error']['message']);
        self::assertTrue($this->stream('aac-high')['enabled']);

        $this->json('PATCH', '/api/stations/visador/streams/aac-high', ['enabled' => false, 'confirm_players' => true]);
        $this->assertStatus(200);
        self::assertFalse($this->stream('aac-high')['enabled']);

        $config = $this->config($player);
        self::assertSame(['mp3'], array_keys($config['streams']));
        self::assertSame('mp3', $config['options']['stream']);
        self::assertNull($config['options']['fallback_stream']);
        // Die gewählten Streams bleiben gespeichert und gelten nach dem Einschalten wieder.
        $this->json('PATCH', '/api/stations/visador/streams/aac-high', ['enabled' => true]);
        $this->assertStatus(200);
        self::assertSame(['aac-high', 'mp3'], array_keys($this->config($player)['streams']));
    }

    public function testPlayerWithoutFallbackTakesAnotherRunningStream(): void
    {
        $player = $this->player('Seitenleiste', ['stream' => 'aac-high']);
        foreach (['aac-high', 'aac-low'] as $slug) {
            $this->json('PATCH', '/api/stations/visador/streams/'.$slug, ['enabled' => false, 'confirm_players' => true]);
            $this->assertStatus(200);
        }
        self::assertSame('mp3', $this->config($player)['options']['stream']);
        // Der eingesprungene Stream zählt als genutzt: Ohne ihn bliebe der Player stumm.
        $this->json('PATCH', '/api/stations/visador/streams/mp3', ['enabled' => false]);
        $this->assertStatus(409);
        $this->json('PATCH', '/api/stations/visador/streams/mp3', ['enabled' => false, 'confirm_players' => true]);
        $this->assertStatus(200);
        $config = $this->config($player);
        self::assertSame([], $config['streams']);
        self::assertNull($config['options']['stream']);
    }

    public function testDisabledPlayersAndUnchangedStreamsNeedNoConfirmation(): void
    {
        $player = $this->player('Seitenleiste', ['stream' => 'aac-high']);
        // Nur das Abschalten fragt nach.
        $this->json('PATCH', '/api/stations/visador/streams/aac-high', ['enabled' => true, 'shoutcast' => true]);
        $this->assertStatus(200);
        $this->json('PATCH', '/api/stations/visador/players/'.$player, ['enabled' => false]);
        $this->json('PATCH', '/api/stations/visador/streams/aac-high', ['enabled' => false]);
        $this->assertStatus(200);
        // Ein schon abgeschalteter Stream fragt nicht noch einmal.
        $this->json('PATCH', '/api/stations/visador/players/'.$player, ['enabled' => true]);
        $this->assertStatus(200);
        $this->json('PATCH', '/api/stations/visador/streams/aac-high', ['enabled' => false]);
        $this->assertStatus(200);
    }

    private function readyHost(): string
    {
        $id = $this->json('POST', '/api/stations/visador/hosts', ['host' => self::HOST])['id'];
        self::assertSame(1, $this->em()->getConnection()->executeStatement('UPDATE custom_hosts SET ownership_ok = true, dns_ok = true, tls_ok = true'));

        return $id;
    }

    /** @param array<string, mixed> $options */
    private function player(string $name, array $options): string
    {
        $body = $this->json('POST', '/api/stations/visador/players', ['name' => $name, 'src' => mb_strtolower($name), 'options' => $options]);
        $this->assertStatus(201);

        return $body['id'];
    }

    /** @return array<string, mixed> */
    private function config(string $player): array
    {
        $body = $this->json('GET', '/player/'.$player.'.json', null, self::OUT);
        $this->assertStatus(200);

        return $body;
    }

    /** @return array<string, mixed> */
    private function stream(string $slug): array
    {
        return array_column($this->json('GET', '/api/stations/visador/streams')['streams'], null, 'template')[$slug];
    }
}
