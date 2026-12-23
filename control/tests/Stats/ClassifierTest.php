<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Settings\Application\SettingsRegistry;
use App\Settings\Application\SettingValidationError;
use App\Stats\Application\Classification;
use App\Stats\Application\Classifier;
use App\Stats\Application\GeoResult;
use App\Stats\Application\ParsedAccess;
use App\Tests\Support\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ClassifierTest extends ApiTestCase
{
    private function channel(string $src): string
    {
        $at = new \DateTimeImmutable('2026-12-19 20:00');
        $access = new ParsedAccess('203.0.113.10', $at, $at->modify('+5 minutes'), 'visador.listen.radio.localhost', null, '/mp3', ['src' => $src], 200, 1000, 'Mozilla/5.0', null);
        /** @var Classifier $classifier */
        $classifier = $this->service(Classifier::class);

        return $classifier->classify($access, new GeoResult())->channel;
    }

    public function testClassifierAcceptsPlayerSrc(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->json('POST', '/api/stations/visador/players', ['name' => 'Seitenleiste', 'src' => 'hlsports-seite', 'options' => ['stream' => 'mp3']]);
        $this->assertStatus(201);

        self::assertSame('hlsports-seite', $this->channel('hlsports-seite'));
        self::assertSame('other', $this->channel('unbekannt'), 'Fremdes src zählt als Vorgabe');
    }

    private function classify(?string $agent, ?string $referer = null): Classification
    {
        $at = new \DateTimeImmutable('2026-12-19 20:00');
        $access = new ParsedAccess('203.0.113.10', $at, $at->modify('+5 minutes'), 'visador.listen.radio.localhost', null, '/mp3', [], 200, 1000, $agent, $referer);

        return $this->service(Classifier::class)->classify($access, new GeoResult());
    }

    private const CHROME_TAIL = 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0';

    /** @return iterable<string, array{string, string|null, string|null}> User-Agent, Player, Gerät */
    public static function agents(): iterable
    {
        yield 'Chrome am Rechner' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) '.self::CHROME_TAIL.' Safari/537.36', 'Chrome', 'Rechner'];
        yield 'Edge am Rechner' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) '.self::CHROME_TAIL.' Safari/537.36 Edg/159.0.0.0', 'Edge', 'Rechner'];
        yield 'Edge am Handy' => ['Mozilla/5.0 (Linux; Android 10; K) '.self::CHROME_TAIL.' Mobile Safari/537.36 EdgA/159.0.0.0', 'Edge', 'Handy'];
        yield 'Edge am iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 EdgiOS/159.0.0.0 Mobile/15E148 Safari/605.1.15', 'Edge', 'Handy'];
        yield 'Opera' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) '.self::CHROME_TAIL.' Safari/537.36 OPR/124.0.0.0', 'Opera', 'Rechner'];
        yield 'Samsung Internet' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/29.0 Chrome/136.0.0.0 Mobile Safari/537.36', 'Samsung Internet', 'Handy'];
        yield 'Android-Tablet im Browser' => ['Mozilla/5.0 (Linux; Android 10; K) '.self::CHROME_TAIL.' Safari/537.36', 'Chrome', 'Tablet'];
        yield 'App mit ExoPlayer' => ['RadioApp/3.1 (Linux;Android 13) ExoPlayerLib/2.18.1', 'ExoPlayer', 'Handy'];
        yield 'App mit Media3' => ['RadioApp/4.0 (Linux;Android 15) AndroidXMedia3/1.8.0', 'ExoPlayer', 'Handy'];
        yield 'Fire TV' => ['Mozilla/5.0 (Linux; Android 9; AFTKA Build/PS7633) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36', 'Chrome', 'Fernseher'];
        yield 'Smart-TV' => ['Mozilla/5.0 (Linux; Tizen 7.0; SMART-TV) AppleWebKit/537.36 (KHTML, like Gecko) Version/7.0 TV Safari/537.36', 'Safari', 'Fernseher'];
        yield 'Apple TV' => ['AppleCoreMedia/1.0.0.22K154 (Apple TV; U; CPU OS 18_1 like Mac OS X; de_de)', 'Apple', 'Fernseher'];
        yield 'HomePod' => ['AppleCoreMedia/1.0.0.22K154 (HomePod; U; CPU OS 18_1 like Mac OS X; de_de)', 'Apple', 'Lautsprecher'];
        yield 'iPhone' => ['AppleCoreMedia/1.0.0.22B83 (iPhone; U; CPU OS 18_1 like Mac OS X; de_de)', 'Apple', 'Handy'];
        yield 'Chromecast' => ['Mozilla/5.0 (X11; Linux aarch64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 CrKey/1.56.500000', 'Chrome', 'Google Cast'];
        yield 'Sonos' => ['Linux UPnP/1.0 Sonos/83.1-61240 (ZPS23)', 'Sonos', 'Lautsprecher'];
        yield 'Android Auto' => ['RadioApp/3.1 (Android Auto; Linux;Android 14) ExoPlayerLib/2.18.1', 'ExoPlayer', 'Auto'];
        yield 'Windows Media Player' => ['NSPlayer/12.00.26100.1882 WMFSDK/12.00.26100.1882', 'Windows Media Player', 'Rechner'];
        yield 'mpv' => ['mpv 0.39.0', 'mpv', null];
        yield 'GStreamer' => ['GStreamer souphttpsrc 1.24.8 libsoup/3.6.0', 'GStreamer', null];
        yield 'unbekannt' => ['radio-client', null, null];
    }

    #[DataProvider('agents')]
    public function testPlayersAndDevices(string $agent, ?string $player, ?string $device): void
    {
        $class = $this->classify($agent);
        self::assertSame([$player, $device, null], [$class->player, $class->device, $class->excludedReason]);
    }

    public function testBotsAreExcludedButPhonesWithBotInTheirNameCount(): void
    {
        foreach (['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'AhrefsBot/7.0', 'UptimeRobot/2.0', 'curl/8.5.0'] as $agent) {
            self::assertSame(Classifier::EXCLUDED_BOT, $this->classify($agent)->excludedReason, $agent);
        }
        $cubot = 'Mozilla/5.0 (Linux; Android 13; CUBOT KINGKONG 9 Build/TP1A) '.self::CHROME_TAIL.' Mobile Safari/537.36';
        self::assertNull($this->classify($cubot)->excludedReason);
        // Die Ausnahme verdeckt nur das eine Wort; ein echter Bot im selben User-Agent fällt weiter heraus.
        self::assertSame(Classifier::EXCLUDED_BOT, $this->classify($cubot.' AdsBot-Google')->excludedReason);

        $this->service(SettingsRegistry::class)->set('stats.bot_exceptions', [], null);
        self::assertSame(Classifier::EXCLUDED_BOT, $this->classify($cubot)->excludedReason);
    }

    public function testDirectoriesAreRecognisedByHostName(): void
    {
        $channel = fn (?string $referer, string $agent = 'Mozilla/5.0'): string => $this->classify($agent, $referer)->channel;
        self::assertSame('radiode', $channel('https://radio.de/s/visador'));
        self::assertSame('radiode', $channel('https://www.radio.de/'));
        self::assertSame('radiode', $channel('https://visador.radioplayer.de/live'));
        self::assertSame('tunein', $channel('https://tunein.com/radio/Visador/'));
        self::assertSame('alexa', $channel(null, 'AlexaMediaPlayer/2.1'));
        self::assertSame('radiode', $channel(null, 'radio.de/5.13.0 (iPhone; iOS 18.1)'));
        // Senderseiten, deren Name auf „radio.de“ endet, und Muster im Pfad sind kein Verzeichnis.
        foreach (['https://www.visadorradio.de/', 'https://visador-radio.de/', 'https://radio.de.example.org/', 'https://example.org/?quelle=tunein', 'https://example.org/alexa-skill'] as $referer) {
            self::assertSame('other', $channel($referer), $referer);
        }
        self::assertSame('other', $channel(null, 'visadorradio.de-App/1.0'));
    }

    public function testPatternsCanRequireAndForbidWords(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('stats.device_patterns', ['Tablet=slate+!mini|pad', 'Rest=slate'], null);
        self::assertSame('Tablet', $this->classify('Slate 9')->device);
        self::assertSame('Rest', $this->classify('Slate Mini')->device);
        self::assertSame('Tablet', $this->classify('SuperPad')->device);
        self::assertNull($this->classify('anderes')->device);
        // Ein Muster nur aus Ausschlüssen träfe fast alles und zählt deshalb als Eingabefehler.
        $this->expectException(SettingValidationError::class);
        $settings->set('stats.device_patterns', ['Alles=!mini'], null);
    }
}
