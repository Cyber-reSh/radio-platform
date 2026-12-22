<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Shared\Application\PlatformConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlatformConfigTest extends TestCase
{
    /** Alle eigenen Namen der Plattform sind für eigene Domains der Sender gesperrt, auch außerhalb von PLATFORM_DOMAIN (Issue 68). */
    public function testOwnNamesCoverEveryAddressOfThePlatform(): void
    {
        $names = $this->config(['ingestDomain' => 'Zuspielung.Example.ORG.', 'ingestLegacyDomain' => 'alt.example.org', 'outDomain' => 'hoeren.example.net'])->ownNames();
        foreach (['zuspielung.example.org', 'alt.example.org', 'hoeren.example.net'] as $name) {
            self::assertContains($name, $names);
        }
        self::assertSame($names, array_values(array_unique($names)));
        self::assertNotContains('', $names);
    }

    /** @param array<string, string> $over */
    private function config(array $over = []): PlatformConfig
    {
        $v = $over + ['ingestDomain' => '', 'ingestLegacyDomain' => '', 'outDomain' => '', 'ingestLegacyPort' => '8000', 'encoderPortsPublic' => '0', 'legacy' => ''];

        return new PlatformConfig('radio.example', 'stream.radio.example', 'app.radio.example', 'ingest.radio.example', 'https://origin.radio.example',
            'http://icecast:8000', 'http://encoder:9100', '8100-8299', $v['legacy'], '', 'var/f', '/tmp', '10000',
            $v['ingestDomain'], $v['ingestLegacyDomain'], $v['outDomain'], $v['ingestLegacyPort'], $v['encoderPortsPublic']);
    }

    public function testDefaultsFollowPlatformDomain(): void
    {
        $c = $this->config();
        self::assertSame('wismar.in.radio.example', $c->ingestHostFor('wismar'));
        self::assertSame('wismar.in-legacy.radio.example', $c->ingestLegacyHostFor('wismar'));
        self::assertSame('wismar.out.radio.example', $c->outHostFor('wismar'));
        self::assertSame('https://wismar.out.radio.example/mp3', $c->outStreamUrl('wismar', 'mp3'));
        self::assertSame(8000, $c->ingestLegacyPort);
        self::assertFalse($c->encoderPortsPublic);
    }

    public function testOutHostResolvesStation(): void
    {
        $c = $this->config();
        self::assertSame('wismar', $c->stationSlugFromOutHost('wismar.out.radio.example'));
        self::assertSame('wismar', $c->stationSlugFromOutHost('Wismar.Out.Radio.Example.:443'));
        self::assertNull($c->stationSlugFromOutHost('a.b.out.radio.example'));
        self::assertNull($c->stationSlugFromOutHost('out.radio.example'));
        self::assertNull($c->stationSlugFromOutHost('wismar.in.radio.example'));
        self::assertSame('luebeck', $this->config(['outDomain' => 'hoeren.example.org'])->stationSlugFromOutHost('luebeck.hoeren.example.org'));
    }

    public function testOtherValuesAreUsed(): void
    {
        $c = $this->config(['ingestDomain' => 'Zuspielung.Example.ORG.', 'ingestLegacyDomain' => 'alt.example.org', 'outDomain' => 'hoeren.example.org', 'ingestLegacyPort' => '8443', 'encoderPortsPublic' => '1']);
        self::assertSame('wismar.zuspielung.example.org', $c->ingestHostFor('wismar'));
        self::assertSame('wismar.alt.example.org', $c->ingestLegacyHostFor('wismar'));
        self::assertSame('http://wismar.hoeren.example.org/;', $c->outStreamUrl('wismar', ';', 'http'));
        self::assertSame(8443, $c->ingestLegacyPort);
        self::assertTrue($c->encoderPortsPublic);
    }

    public function testEmptyLegacyPortDisablesLegacyIngest(): void
    {
        $c = $this->config(['ingestLegacyPort' => '0']);
        self::assertNull($c->ingestLegacyPort);
        self::assertNull($c->ingestLegacyHostFor('wismar'));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function invalid(): iterable
    {
        yield 'Domain mit Leerzeichen' => [['outDomain' => 'out radio.example'], 'OUT_DOMAIN'];
        yield 'gleiche Domains' => [['ingestDomain' => 'x.radio.example', 'outDomain' => 'x.radio.example'], 'verschieden'];
        yield 'Port 443' => [['ingestLegacyPort' => '443'], 'INGEST_LEGACY_PORT'];
        yield 'Port im Bereich der Sendeprogramme' => [['ingestLegacyPort' => '8150'], 'ENCODER_PORT_RANGE'];
        yield 'Port gleich Altport' => [['ingestLegacyPort' => '8040', 'legacy' => '8040'], 'LEGACY_LISTENER_PORTS'];
        yield 'Schalter unbekannt' => [['encoderPortsPublic' => 'ja'], 'ENCODER_PORTS_PUBLIC'];
    }

    /** @param array<string, string> $over */
    #[DataProvider('invalid')]
    public function testInvalidValuesAreExplained(array $over, string $expected): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);
        $this->config($over);
    }
}
