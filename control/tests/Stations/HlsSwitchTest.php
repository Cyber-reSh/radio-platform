<?php

declare(strict_types=1);

namespace App\Tests\Stations;

use App\Delivery\Application\HlsDelivery;
use App\Shared\Application\PlatformConfig;
use App\Tests\Support\ApiTestCase;

/** Schalter „HLS“ eines Senders über die API. */
final class HlsSwitchTest extends ApiTestCase
{
    private const BALANCER = ['Authorization' => 'Bearer dev-balancer-token'];

    public function testSwitchTurnsHlsOnAndOff(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $detail = $this->json('GET', '/api/stations/visador');
        self::assertSame(['enabled' => false, 'available' => true, 'url' => 'https://visador.listen.radio.localhost/hls/live.m3u8'], $detail['hls']);

        $on = $this->json('PATCH', '/api/stations/visador', ['hls_enabled' => true]);
        $this->assertStatus(200);
        self::assertTrue($on['hls']['enabled']);
        self::assertTrue($this->json('GET', '/api/stations/visador')['hls']['enabled']);
        // Der Verteiler erfährt es mit der nächsten Tabelle.
        self::assertSame(['visador'], array_column($this->json('GET', '/api/internal/routing', null, self::BALANCER)['hls'], 'station'));

        $this->login($this->em()->getRepository(\App\Accounts\Domain\User::class)->findOneBy([]) ?? self::fail('Konto fehlt'));
        self::assertFalse($this->json('PATCH', '/api/stations/visador', ['hls_enabled' => false])['hls']['enabled']);
        self::assertSame([], $this->json('GET', '/api/internal/routing', null, self::BALANCER)['hls']);
    }

    public function testSwitchNeedsABoolean(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $error = $this->json('PATCH', '/api/stations/visador', ['hls_enabled' => 'ja']);
        $this->assertStatus(422);
        self::assertStringContainsString('HLS', $error['error']['message']);
    }

    public function testWithoutKeyHlsCannotBeTurnedOn(): void
    {
        $withoutKey = new HlsDelivery($this->service(PlatformConfig::class), '  ');
        self::assertFalse($withoutKey->available());
        self::assertTrue((new HlsDelivery($this->service(PlatformConfig::class), 'test-hls-signing-key-0123456789abcdef'))->available());

        $this->login($this->createUser());
        $this->createStation();
        static::getContainer()->set(HlsDelivery::class, $withoutKey);
        self::assertFalse($this->json('GET', '/api/stations/visador')['hls']['available']);
        $error = $this->json('PATCH', '/api/stations/visador', ['hls_enabled' => true]);
        $this->assertStatus(422);
        self::assertSame('HLS ist auf dieser Plattform noch nicht eingerichtet: Der Schlüssel für die Links fehlt. Der Betreiber rollt die Plattform neu aus (deploy.sh erzeugt HLS_SIGNING_KEY in der .env), danach lässt sich HLS einschalten.', $error['error']['message']);
        self::assertSame('Der Schlüssel für HLS fehlt auf der Plattform.', $error['error']['fields']['hls_enabled']);
        // Ausschalten geht auch ohne Schlüssel.
        $this->json('PATCH', '/api/stations/visador', ['hls_enabled' => false]);
        $this->assertStatus(200);
    }
}
