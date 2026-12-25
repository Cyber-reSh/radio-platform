<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Stats\Application\ListeningSite;
use App\Stats\Application\ParsedAccess;
use App\Tests\Support\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Von der Webseite, über die jemand hört, bleibt nur der Name (Issue 179). */
final class ListeningSiteTest extends ApiTestCase
{
    /** @return iterable<string, array{?string, ?string, ?string}> Angabe des Players, Referer, Ergebnis */
    public static function sources(): iterable
    {
        yield 'Referer mit Pfad und Parametern' => [null, 'https://www.visador.test/live?user=max#x', 'visador.test'];
        yield 'nur die Herkunft' => [null, 'https://visador.test/', 'visador.test'];
        yield 'Port und Großschreibung' => [null, 'http://Radio.Visador.TEST:8080/', 'radio.visador.test'];
        yield 'mobile Ausgabe' => [null, 'https://m.visador.test/', 'visador.test'];
        yield 'Punkt am Ende' => [null, 'https://visador.test./', 'visador.test'];
        yield 'Umlaute' => [null, 'https://www.xn--mller-kva.test/', 'müller.test'];
        yield 'Zugangsdaten in der Adresse' => [null, 'https://max:geheim@visador.test/', 'visador.test'];
        yield 'Angabe des Players geht vor' => ['www.zeitung.test', 'https://visador.out.radio.test/', 'zeitung.test'];
        yield 'unbrauchbare Angabe des Players' => ['<script>', 'https://visador.test/', 'visador.test'];
        yield 'Angabe ohne Referer' => ['zeitung.test', null, 'zeitung.test'];
        yield 'keine Angabe' => [null, null, null];
        yield 'App als Herkunft' => [null, 'android-app://com.example.radio/', null];
        yield 'IP-Adresse' => [null, 'http://192.168.1.20/radio.html', null];
        yield 'IPv6-Adresse' => [null, 'http://[2001:db8::1]/', null];
        yield 'Rechner im Haus' => [null, 'http://localhost:3000/', null];
        yield 'kein Hostname' => [null, 'https://', null];
        yield 'zu lang' => [str_repeat('a.', 130).'test', null, null];
    }

    #[DataProvider('sources')]
    public function testOnlyTheNameOfTheSiteRemains(?string $site, ?string $referer, ?string $expected): void
    {
        self::assertSame($expected, $this->service(ListeningSite::class)->of($this->access($site, $referer)));
    }

    public function testPrefixesFollowSettings(): void
    {
        $this->service(SettingsRegistry::class)->set('stats.site_prefixes', ['player'], null);
        $sites = $this->service(ListeningSite::class);
        self::assertSame('visador.test', $sites->of($this->access(null, 'https://player.visador.test/')));
        self::assertSame('www.visador.test', $sites->of($this->access(null, 'https://www.visador.test/')));
        // Bliebe nur die Endung übrig, gehört die Vorsilbe zum Namen.
        self::assertSame('player.test', $sites->of($this->access(null, 'https://player.test/')));
    }

    /** Ohne Webseite davor nennt der Referer die Hörer-Adresse, auf der das Fenster des Players liegt. */
    public function testPlayerWindowIsNoWebsite(): void
    {
        $sites = $this->service(ListeningSite::class);
        $window = $this->service(PlatformConfig::class)->outHostFor('radio8');
        self::assertNull($sites->of($this->access(null, 'https://'.$window.'/')));
        self::assertNull($sites->of($this->access($window, null)));
        self::assertSame('zeitung.test', $sites->of($this->access('www.zeitung.test', 'https://'.$window.'/')));
    }

    /** Auf der eigenen Domain eines Senders liegt das Fenster des Players auf derselben Adresse wie der Ton. */
    public function testPlayerWindowOnTheStationsOwnDomain(): void
    {
        $sites = $this->service(ListeningSite::class);
        self::assertNull($sites->of($this->access(null, 'https://hoeren.visador.test/', 'hoeren.visador.test')));
        self::assertSame('visador.test', $sites->of($this->access(null, 'https://www.visador.test/', 'hoeren.visador.test')));
    }

    private function access(?string $site, ?string $referer, string $host = 'visador.out.radio.test'): ParsedAccess
    {
        $at = new \DateTimeImmutable('2026-12-16 20:00:00+00:00');

        return new ParsedAccess('203.0.113.10', $at, $at->modify('+5 minutes'), $host, null, '/mp3', $site === null ? [] : ['site' => $site], 200, 1000, 'Mozilla/5.0', $referer);
    }
}
