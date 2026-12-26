<?php

declare(strict_types=1);

namespace App\Tests\Video;

use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;

/** Öffentliche Seite mit dem Bild eines Senders auf seiner Hörer-Adresse. */
final class VideoPageTest extends ApiTestCase
{
    private const HOST = ['HTTP_HOST' => 'visador.listen.radio.localhost'];

    /** @param array<string, string> $server */
    private function page(string $query = '', array $server = self::HOST): string
    {
        $this->client->request('GET', '/player/video'.$query, [], [], $server);

        return (string) $this->client->getResponse()->getContent();
    }

    private function header(string $name): ?string
    {
        return $this->client->getResponse()->headers->get($name);
    }

    private function channel(bool $enabled = true): string
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->json('POST', '/api/stations/visador/video/key');
        $this->json('PATCH', '/api/stations/visador/video', ['enabled' => $enabled]);
        $this->assertStatus(200);
        $version = trim((string) $this->json('GET', '/api/meta')['version']);
        $this->client->request('GET', '/api/logout');

        return $version;
    }

    public function testPageCarriesEverythingTheScriptNeeds(): void
    {
        $version = $this->channel();
        $html = $this->page();
        $this->assertStatus(200);
        self::assertStringStartsWith('text/html', (string) $this->header('Content-Type'));
        self::assertStringContainsString('<title>Visador Radio · Live-Bild</title>', $html);
        self::assertStringContainsString('data-source="https://visador.listen.radio.localhost/video/live.m3u8?src=web"', $html);
        self::assertStringContainsString('data-hls-script="https://visador.listen.radio.localhost/player/hls-'.$version.'.js"', $html);
        self::assertStringContainsString('data-hls-integrity="sha384-'.base64_encode((string) hash_file('sha384', __DIR__.'/../Fixtures/player-hls.js', true)).'"', $html);
        self::assertStringContainsString('data-retry-seconds="15"', $html);
        self::assertStringContainsString('data-native-vendors="Apple"', $html);
        self::assertStringContainsString('<script src="/player/video-'.$version.'.js" defer></script>', $html);
        self::assertStringContainsString('<video controls playsinline muted autoplay', $html);
        // Einbetten in fremde Seiten ist erlaubt, eigenes Skript kommt nur von dieser Adresse, und es gibt kein Cookie.
        $csp = (string) $this->header('Content-Security-Policy');
        self::assertStringContainsString('frame-ancestors *', $csp);
        self::assertStringContainsString("default-src 'self'", $csp);
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        self::assertSame('max-age=5, public', $this->header('Cache-Control'));

        // Der Verbreitungsweg aus der Adresse geht in die Statistik, wenn er wie einer aussieht.
        self::assertStringContainsString('live.m3u8?src=app"', $this->page('?src=App'));
        self::assertStringContainsString('live.m3u8?src=web"', $this->page('?src=%22%3E%3Cscript%3E'));
        self::assertStringNotContainsString('<script>', $this->page('?src=%22%3E%3Cscript%3E'));

        $this->service(SettingsRegistry::class)->set('video.page_retry_seconds', 40, null);
        self::assertStringContainsString('data-retry-seconds="40"', $this->page());

        // Welche Browser mit ihrem eigenen HLS spielen, kommt aus den Einstellungen; der Trenner kommt in keinem Eintrag vor.
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('video.page_native_vendors', ['Apple', 'Samsung Electronics'], null);
        self::assertStringContainsString('data-native-vendors="Apple|Samsung Electronics"', $this->page());
        $settings->set('video.page_native_vendors', [], null);
        self::assertStringContainsString('data-native-vendors=""', $this->page());
        foreach (['Apple|Google', '"><script>'] as $bad) {
            try {
                $settings->set('video.page_native_vendors', [$bad], null);
                self::fail(sprintf('video.page_native_vendors nahm „%s“ an.', $bad));
            } catch (\App\Settings\Application\SettingValidationError $error) {
                self::assertStringContainsString('Teil des Herstellernamens', $error->getMessage());
            }
        }
    }

    public function testStationWithoutVideoExplainsItself(): void
    {
        $this->channel(false);
        $html = $this->page();
        $this->assertStatus(404);
        self::assertStringContainsString('Dieser Sender zeigt kein Bild. Frag beim Sender nach, ob und wann er überträgt.', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertSame('no-store, private', $this->header('Cache-Control'));

        $this->page('', ['HTTP_HOST' => 'unbekannt.listen.radio.localhost']);
        $this->assertStatus(404);
    }

    public function testScriptIsServedWithItsVersion(): void
    {
        $version = $this->channel();
        $this->client->request('GET', '/player/video-'.$version.'.js', [], [], self::HOST);
        $this->assertStatus(200);
        self::assertSame((string) file_get_contents(__DIR__.'/../Fixtures/player-video.js'), (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('immutable', (string) $this->header('Cache-Control'));
        self::assertStringStartsWith('text/javascript', (string) $this->header('Content-Type'));

        $this->client->request('GET', '/player/video-0.0.1.js', [], [], self::HOST);
        $this->assertStatus(404);
        self::assertStringContainsString('Das Skript in Version 0.0.1 gibt es hier nicht mehr', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $this->header('Cache-Control'));
    }

    public function testRetrySettingHasBounds(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        foreach ([4, 301] as $outside) {
            try {
                $settings->set('video.page_retry_seconds', $outside, null);
                self::fail(sprintf('video.page_retry_seconds nahm %d an.', $outside));
            } catch (\App\Settings\Application\SettingValidationError $error) {
                self::assertSame('Der Wert für „Erneuter Versuch auf der Seite mit dem Bild“ muss zwischen 5 und 300 Sekunden liegen.', $error->getMessage());
            }
        }
    }
}
