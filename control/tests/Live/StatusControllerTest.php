<?php

declare(strict_types=1);

namespace App\Tests\Live;

use App\Settings\Application\SettingsRegistry;

final class StatusControllerTest extends LiveTestCase
{
    private function get(string $uri): string
    {
        $this->client->request('GET', $uri);

        return (string) $this->client->getResponse()->getContent();
    }

    public function testShoutcast7FormatHasSevenFields(): void
    {
        $station = $this->createStation('visador');
        $this->connectSource($station);
        $this->playTitles($station, [['09:58:00', 'Mötley Crüe - Dr. Feelgood']]);
        $this->poller([$this->icecastFixture()])->poll();

        $body = $this->get('/status/visador/shoutcast-7');
        $this->assertStatus(200);
        self::assertSame('text/html; charset=utf-8', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame('<html><body>10,1,10,5000,10,128,Mötley Crüe - Dr. Feelgood</body></html>', $body);

        $this->settings()->set('status.max_listeners', 250, null);
        self::assertSame('<html><body>3,1,10,250,3,128,Mötley Crüe - Dr. Feelgood</body></html>', $this->get('/status/visador/shoutcast-7?stream=aac-high'));
    }

    public function testShoutcastStatsAsXmlAndJson(): void
    {
        $station = $this->createStation('visador');
        $this->connectSource($station);
        $this->playTitles($station, [['09:58:00', 'Mötley Crüe & <Co>']]);
        $this->poller([$this->icecastFixture()])->poll();

        $xml = $this->get('/status/visador/shoutcast-stats?stream=aac-high');
        $this->assertStatus(200);
        self::assertSame('text/xml; charset=utf-8', $this->client->getResponse()->headers->get('Content-Type'));
        $doc = simplexml_load_string($xml);
        self::assertNotFalse($doc);
        self::assertSame('SHOUTCASTSERVER', $doc->getName());
        self::assertSame('3', (string) $doc->CURRENTLISTENERS);
        self::assertSame('1', (string) $doc->STREAMSTATUS);
        self::assertSame('Mötley Crüe & <Co>', (string) $doc->SONGTITLE);
        self::assertSame('Visador Radio', (string) $doc->SERVERTITLE);
        self::assertSame('/aac-high', (string) $doc->STREAMPATH);
        self::assertSame('https://visador.listen.radio.localhost', (string) $doc->SERVERURL);

        $this->settings()->set('status.max_listeners', 250, null);
        $json = json_decode($this->get('/status/visador/shoutcast-stats?stream=mp3&json=1'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(250, $json['maxlisteners']);
        self::assertSame('audio/mpeg', $json['content']);
    }

    public function testCurrentSongIsUtf8(): void
    {
        $station = $this->createStation('visador');
        $this->playTitles($station, [['09:58:00', 'Mötley Crüe - Dr. Feelgood']]);

        $body = $this->get('/status/visador/currentsong');
        $this->assertStatus(200);
        self::assertSame('text/plain; charset=utf-8', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame("Mötley Crüe - Dr. Feelgood\n", $body);
        self::assertTrue(mb_check_encoding($body, 'UTF-8'));
    }

    public function testPlayedHtmlFollowsHistorySetting(): void
    {
        $station = $this->createStation('visador');
        $this->playTitles($station, [['09:00:00', 'A - Eins'], ['09:04:00', 'B - Zwei'], ['09:08:00', 'C - Drei'], ['09:12:00', 'D - Vier & <Fünf>']]);
        $this->settings()->set('status.played_history_size', 3, null);

        $body = $this->get('/status/visador/played-html');
        $this->assertStatus(200);
        self::assertSame(3, substr_count($body, '<tr><td>'));
        self::assertStringContainsString('<tr><td>09:12:00</td><td>D - Vier &amp; &lt;Fünf&gt;</td></tr>', $body);
        self::assertStringNotContainsString('Eins', $body);
    }

    public function testIcecastJsonListsAllStreams(): void
    {
        $this->createStation('visador');
        $this->poller([$this->icecastFixture()])->poll();

        $this->client->request('GET', '/status/visador/icecast-json');
        $this->assertStatus(200);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $sources = $data['icestats']['source'];
        self::assertCount(3, $sources, "aac-low, aac-high und mp3 sind ab Werk an.");
        $mp3 = array_values(array_filter($sources, static fn (array $s): bool => str_ends_with($s['listenurl'], '/visador/mp3')))[0];
        self::assertSame('https://stream.radio.localhost/visador/mp3', $mp3['listenurl']);
        self::assertSame(7, $mp3['listeners']);
        self::assertSame('audio/mpeg', $mp3['server_type']);
        self::assertSame(10, $data['icestats']['listeners_total']);
    }

    public function testStatusOfUnknownStationIs404WithGermanText(): void
    {
        $body = $this->get('/status/gibtsnicht/currentsong');
        $this->assertStatus(404);
        self::assertSame('text/plain; charset=utf-8', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('Diesen Sender gibt es hier nicht.', $body);

        $this->createStation('visador');
        $body = $this->get('/status/visador/shoutcast-7?stream=opus');
        $this->assertStatus(404);
        self::assertStringContainsString('Den Stream „opus“ gibt es bei diesem Sender nicht.', $body);
    }

    public function testLiveEndpointNeedsLoginAndReturnsSnapshot(): void
    {
        $this->createStation('visador');
        $this->json('GET', '/api/stations/visador/live');
        $this->assertStatus(401);

        $this->poller([$this->icecastFixture()])->poll();
        $this->login($this->createUser());
        $body = $this->json('GET', '/api/stations/visador/live');
        $this->assertStatus(200);
        self::assertSame(10, $body['live']['listeners_total']);
        self::assertSame('stopped', $body['live']['encoder_state']);
    }

    private function settings(): SettingsRegistry
    {
        /** @var SettingsRegistry $settings */
        $settings = $this->service(SettingsRegistry::class);

        return $settings;
    }
}
