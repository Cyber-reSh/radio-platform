<?php

declare(strict_types=1);

namespace App\Tests\Stations;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Stations\Application\TargetGuard;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeDnsResolver;
use PHPUnit\Framework\Attributes\DataProvider;

/** Abholadressen und Weiterleitungsziele dürfen nicht ins interne Netz zeigen (Issue 60). */
final class TargetGuardTest extends ApiTestCase
{
    /** @return iterable<string, array{string}> */
    public static function internalTargets(): iterable
    {
        foreach (['127.0.0.1', '10.1.2.3', '172.21.0.4', '192.168.1.1', '169.254.169.254', '100.114.178.147', '0.0.0.0', '::1', 'fd00::1', 'fe80::1', '::ffff:127.0.0.1', 'control', 'icecast', 'localhost', '2130706433', '127.1', '0x7f.1'] as $host) {
            yield $host => [$host];
        }
    }

    #[DataProvider('internalTargets')]
    public function testInternalTargetsAreRefused(string $host): void
    {
        self::assertNotNull($this->service(TargetGuard::class)->problem($host));
    }

    public function testNameResolvingToAnInternalAddressIsRefused(): void
    {
        FakeDnsResolver::address('rebind.example.org', ['93.184.216.34', '10.0.0.7']);
        $problem = $this->service(TargetGuard::class)->problem('rebind.example.org');
        self::assertNotNull($problem);
        self::assertStringContainsString('internes Netz', $problem);
    }

    /** Eine Störung im DNS darf einen laufenden Sender nicht anhalten (Issue 191). */
    public function testATargetStaysAllowedWhileDnsDoesNotAnswer(): void
    {
        FakeDnsResolver::outage();
        try {
            self::assertNull($this->service(TargetGuard::class)->problem('stream.sender.example'));
        } finally {
            FakeDnsResolver::outage(false);
        }
    }

    public function testPublicTargetsAreAccepted(): void
    {
        FakeDnsResolver::address('partner.example.org', ['93.184.216.34']);
        $guard = $this->service(TargetGuard::class);
        self::assertNull($guard->problem('partner.example.org'));
        self::assertNull($guard->problem('93.184.216.34'));
        self::assertNull($guard->problem('unbekannt.example.org'));
    }

    public function testNetworksAndExceptionsComeFromSettings(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $guard = $this->service(TargetGuard::class);
        $settings->set('security.blocked_networks', ['93.184.216.0/24'], null);
        self::assertNotNull($guard->problem('93.184.216.34'));
        self::assertNull($guard->problem('10.1.2.3'));
        $settings->set('security.blocked_networks', ['10.0.0.0/8'], null);
        $settings->set('security.allowed_targets', ['10.1.2.3/32', 'relais'], null);
        self::assertNull($guard->problem('10.1.2.3'));
        self::assertNull($guard->problem('relais'));
        self::assertNotNull($guard->problem('10.1.2.4'));
    }

    public function testRelayAndPullAddressAreRefusedWithAMessage(): void
    {
        $this->createStation();
        $this->login($this->createUser());
        $body = $this->json('POST', '/api/stations/visador/relays', ['stream' => 'mp3', 'protocol' => 'shoutcast', 'host' => 'icecast', 'port' => 8000, 'password' => 'x']);
        $this->assertStatus(422);
        self::assertStringContainsString('internes Netz', $body['error']['message']);
        foreach (['http://control:8080/api/internal/traefik', 'http://93.184.216.34@127.0.0.1/x', 'http://[::1]:8000/a', 'http://93.184.216.34\\@127.0.0.1/'] as $url) {
            $this->json('PATCH', '/api/stations/visador', ['source_mode' => 'pull', 'pull_url' => $url]);
            $this->assertStatus(422, $url);
        }
    }
}
