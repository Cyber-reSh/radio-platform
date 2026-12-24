<?php

declare(strict_types=1);

namespace App\Tests\Delivery;

use App\Delivery\Application\DnsCheck;
use App\Delivery\Application\DnsQueryFailed;
use App\Delivery\Infrastructure\SystemDnsResolver;
use App\Shared\Application\PlatformConfig;
use App\Tests\Support\FakeDnsResolver;
use PHPUnit\Framework\TestCase;

final class DnsCheckTest extends TestCase
{
    protected function setUp(): void
    {
        FakeDnsResolver::reset();
    }

    private function check(string $publicIps = '203.0.113.10,2001:db8::10'): DnsCheck
    {
        $platform = new PlatformConfig('radio.example', 'stream.radio.example', 'app.radio.example', 'ingest.radio.example',
            'https://origin.radio.example', 'http://icecast:8000', 'http://encoder:9100', '8100-8299', '8040', $publicIps, 'var/fallback', '.');

        return new DnsCheck(new FakeDnsResolver(), $platform);
    }

    private function checkWithAlias(string $alias): DnsCheck
    {
        $platform = new PlatformConfig('radio.example', 'stream.radio.example', 'app.radio.example', 'ingest.radio.example',
            'https://origin.radio.example', 'http://icecast:8000', 'http://encoder:9100', '8100-8299', '8040', '', 'var/fallback', '.', acmeAliasDomain: $alias);

        return new DnsCheck(new FakeDnsResolver(), $platform);
    }

    public function testDnsAliasOffWithoutSetting(): void
    {
        $result = $this->checkWithAlias('')->checkTls('radio.kunde.de', 'dns-alias', true);
        self::assertFalse($result->ok);
        self::assertStringContainsString('DNS-Alias sind auf dieser Plattform aus', $result->message);
    }

    public function testDnsAliasTargetFollowsSetting(): void
    {
        FakeDnsResolver::cname('_acme-challenge.radio.kunde.de', 'radio-kunde-de.zertifikate.example.net');
        self::assertTrue($this->checkWithAlias('zertifikate.example.net')->checkTls('radio.kunde.de', 'dns-alias', true)->ok);
        self::assertFalse($this->checkWithAlias('acme.radio.example')->checkTls('radio.kunde.de', 'dns-alias', true)->ok);
    }

    public function testHttpTlsFollowsDns(): void
    {
        self::assertTrue($this->checkWithAlias('')->checkTls('radio.kunde.de', 'http', true)->ok);
        $result = $this->checkWithAlias('')->checkTls('radio.kunde.de', 'http', false);
        self::assertFalse($result->ok);
        self::assertSame('Das Zertifikat kommt, sobald die Domain auf die Plattform zeigt.', $result->message);
    }

    public function testDnsCheckAcceptsCnameToPlatform(): void
    {
        FakeDnsResolver::cname('listen.visador.example', 'stream.radio.example');

        $result = $this->check()->check('Listen.Visador.Example.');
        self::assertTrue($result->ok);
        self::assertSame('listen.visador.example zeigt per CNAME auf stream.radio.example.', $result->message);
    }

    public function testDnsCheckAcceptsAddressesInPublicIps(): void
    {
        FakeDnsResolver::address('listen.visador.example', ['203.0.113.10', '2001:0db8:0:0:0:0:0:10']);

        self::assertTrue($this->check()->pointsToPlatform('listen.visador.example'));
    }

    public function testDnsCheckRejectsForeignAddress(): void
    {
        FakeDnsResolver::address('listen.visador.example', ['203.0.113.10', '198.51.100.7']);

        $result = $this->check()->check('listen.visador.example');
        self::assertFalse($result->ok);
        self::assertStringContainsString('zeigt auf 198.51.100.7. Das ist nicht die Plattform (203.0.113.10, 2001:db8::10)', $result->message);
        self::assertStringContainsString('CNAME nach stream.radio.example', $result->message);
    }

    public function testDnsCheckExplainsMissingRecord(): void
    {
        $result = $this->check()->check('listen.visador.example');
        self::assertFalse($result->ok);
        self::assertSame('Für listen.visador.example gibt es noch keinen DNS-Eintrag. Lege beim Anbieter der Domain einen CNAME auf stream.radio.example an.', $result->message);
    }

    public function testAnOutageOfTheResolverIsNoMissingRecord(): void
    {
        FakeDnsResolver::outage();
        $result = $this->check()->check('listen.visador.example');
        self::assertFalse($result->ok);
        self::assertTrue($result->undetermined);
        self::assertStringContainsString('Die DNS-Abfrage für listen.visador.example kam nicht durch.', $result->message);
        self::assertStringNotContainsString('Lege', $result->message);
        self::assertTrue($this->checkWithAlias('acme.radio.example')->checkTls('radio.kunde.de', 'dns-alias', true)->undetermined);
    }

    public function testUnknownPlatformAddressesAreNoFaultOfTheDomain(): void
    {
        FakeDnsResolver::address('listen.visador.example', ['192.0.2.44']);
        $result = $this->check('')->check('listen.visador.example');
        self::assertFalse($result->ok);
        self::assertTrue($result->undetermined);
        self::assertStringContainsString('Frag den Betrieb', $result->message);
    }

    /** PHP meldet eine Störung mit false und einen fehlenden Eintrag mit einer leeren Liste. */
    public function testSystemResolverTellsOutageFromMissingRecord(): void
    {
        self::assertSame([], (new SystemDnsResolver(static fn (): array => []))->cnames('listen.visador.example'));
        $this->expectException(DnsQueryFailed::class);
        (new SystemDnsResolver(static fn (): false => false))->cnames('listen.visador.example');
    }

    public function testWithoutPublicIpsTheAddressesOfThePlatformHostCount(): void
    {
        FakeDnsResolver::address('stream.radio.example', ['192.0.2.44']);
        FakeDnsResolver::address('listen.visador.example', ['192.0.2.44']);
        FakeDnsResolver::address('listen.wismar.example', ['203.0.113.10']);

        self::assertTrue($this->check('')->pointsToPlatform('listen.visador.example'));
        self::assertFalse($this->check('')->pointsToPlatform('listen.wismar.example'));
    }
}
