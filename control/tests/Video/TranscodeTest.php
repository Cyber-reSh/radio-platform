<?php

declare(strict_types=1);

namespace App\Tests\Video;

use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Kodierung der Qualitäten: Sobald Bild ankommt, holt die Annahme bei control die Argumente für ffmpeg ab, liest das
 * Bild bei sich selbst (RTSP) und meldet, dass der Sender überträgt.
 */
final class TranscodeTest extends ApiTestCase
{
    private const INGEST = ['Authorization' => 'Basic dmlkZW86ZGV2LXZpZGVvLWluZ2VzdC10b2tlbg=='];

    public function testPlanEncodesThePlatformLadder(): void
    {
        $this->channel();
        $args = $this->plan('visador?height=1080&audio=1');

        self::assertSame('[0:v]split=3[s0][s1][s2];[s0]scale=-2:1080[v0];[s1]scale=-2:720[v1];[s2]scale=-2:480[v2]', self::after($args, '-filter_complex'));
        self::assertSame('v:0,a:0,name:1080p v:1,a:1,name:720p v:2,a:2,name:480p', self::after($args, '-var_stream_map'));
        self::assertSame(['[v0]', '0:a:0', '[v1]', '0:a:0', '[v2]', '0:a:0'], self::all($args, '-map'));
        self::assertSame(['6000k', '6600k', '12000k'], [self::after($args, '-b:v:0'), self::after($args, '-maxrate:v:0'), self::after($args, '-bufsize:v:0')]);
        self::assertSame(['3000k', '1200k'], [self::after($args, '-b:v:1'), self::after($args, '-b:v:2')]);
        self::assertSame(['libx264', 'veryfast', 'yuv420p', '30'], [self::after($args, '-c:v'), self::after($args, '-preset'), self::after($args, '-pix_fmt'), self::after($args, '-fpsmax')]);
        // Jedes Segment beginnt mit einem Schlüsselbild, unabhängig von der Bildrate der Zuspielung.
        self::assertSame(['expr:gte(t,n_forced*4)', '0'], [self::after($args, '-force_key_frames'), self::after($args, '-sc_threshold')]);
        self::assertSame(['aac', '128k', '2'], [self::after($args, '-c:a'), self::after($args, '-b:a'), self::after($args, '-ac')]);
        self::assertSame(['hls', '4', '6', '5'], [self::after($args, '-f'), self::after($args, '-hls_time'), self::after($args, '-hls_list_size'), self::after($args, '-hls_delete_threshold')]);
        // Nach einer Unterbrechung setzt die Liste mit #EXT-X-DISCONTINUITY fort.
        self::assertSame('delete_segments+append_list+discont_start+independent_segments+omit_endlist+temp_file', self::after($args, '-hls_flags'));
        self::assertSame(['%v/%d.ts', 'master.m3u8'], [self::after($args, '-hls_segment_filename'), self::after($args, '-master_pl_name')]);
        self::assertSame('%v/index.m3u8', end($args));
        // Eingang und Zugangsdaten setzt die Annahme selbst davor: control nennt weder Adresse noch Token.
        self::assertNotContains('-i', $args);
        self::assertStringNotContainsString('dev-video-ingest-token', implode("\n", $args));
    }

    public function testLadderOfTheChannelAlone(): void
    {
        $this->channel(['720:2500']);
        $args = $this->plan('visador?height=1080&audio=1');

        self::assertSame('[0:v]split=1[s0];[s0]scale=-2:720[v0]', self::after($args, '-filter_complex'));
        self::assertSame('v:0,a:0,name:720p', self::after($args, '-var_stream_map'));
        self::assertSame(['2500k', '2750k', '5000k'], [self::after($args, '-b:v:0'), self::after($args, '-maxrate:v:0'), self::after($args, '-bufsize:v:0')]);
        self::assertNotContains('-b:v:1', $args);
    }

    public function testQualitiesAboveTheIncomingPictureAreDropped(): void
    {
        $this->channel();
        self::assertSame('v:0,a:0,name:720p v:1,a:1,name:480p', self::after($this->plan('visador?height=720&audio=1'), '-var_stream_map'));
        self::assertSame('v:0,a:0,name:480p', self::after($this->plan('visador?height=576&audio=1'), '-var_stream_map'));

        // Kleiner als jede Qualität der Leiter: eine Qualität in der Höhe der Zuspielung mit der kleinsten Bitrate.
        $small = $this->plan('visador?height=360&audio=1');
        self::assertSame('[0:v]split=1[s0];[s0]scale=-2:360[v0]', self::after($small, '-filter_complex'));
        self::assertSame('v:0,a:0,name:360p', self::after($small, '-var_stream_map'));
        self::assertSame('1200k', self::after($small, '-b:v:0'));
    }

    public function testPictureWithoutSound(): void
    {
        $this->channel();
        $args = $this->plan('visador?height=1080&audio=0');

        self::assertSame(['[v0]', '[v1]', '[v2]'], self::all($args, '-map'));
        self::assertSame('v:0,name:1080p v:1,name:720p v:2,name:480p', self::after($args, '-var_stream_map'));
        self::assertNotContains('-c:a', $args);
    }

    public function testOtherSettingsReachThePlan(): void
    {
        $this->channel();
        $settings = $this->service(SettingsRegistry::class);
        foreach (['hls.segment_seconds' => 6, 'hls.playlist_segments' => 10, 'hls.spare_segments' => 3, 'video.audio_kbps' => 96, 'video.preset' => 'fast', 'video.max_fps' => 25, 'video.ladder' => ['540:1800'], 'video.maxrate_percent' => 150, 'video.buffer_seconds' => 4] as $key => $value) {
            $settings->set($key, $value, null);
        }
        $args = $this->plan('visador?height=1080&audio=1');

        self::assertSame(['6', '10', '3'], [self::after($args, '-hls_time'), self::after($args, '-hls_list_size'), self::after($args, '-hls_delete_threshold')]);
        self::assertSame('expr:gte(t,n_forced*6)', self::after($args, '-force_key_frames'));
        self::assertSame(['96k', 'fast', '25', '1800k'], [self::after($args, '-b:a'), self::after($args, '-preset'), self::after($args, '-fpsmax'), self::after($args, '-b:v:0')]);
        self::assertSame('v:0,a:0,name:540p', self::after($args, '-var_stream_map'));
        self::assertSame(['2700k', '7200k'], [self::after($args, '-maxrate:v:0'), self::after($args, '-bufsize:v:0')]);
    }

    /** Der Prüflauf mit echtem Bild (deploy/origin/video/tests/transcode.sh) kodiert nach diesen Plänen. */
    public function testPlansOfTheEndToEndTestAreCurrent(): void
    {
        $plans = \dirname(__DIR__, 3).'/deploy/origin/video/tests/plans/';
        $this->channel();
        self::assertStringEqualsFile($plans.'default-720.txt', $this->lastText('visador?height=720&audio=1'));
        $this->json('PATCH', '/api/stations/visador/video', ['ladder' => ['720:2500']]);
        self::assertStringEqualsFile($plans.'single-720.txt', $this->lastText('visador?height=720&audio=1'));
    }

    public function testNoPlanWithoutAChannelThatIsOn(): void
    {
        $this->channel();
        $cases = [
            'gibt-es-nicht?height=720&audio=1' => [404, 'not_found', 'gibt es nicht'],
            'visador?audio=1' => [422, 'invalid_input', 'Bildhöhe'],
            'visador?height=20&audio=1' => [422, 'invalid_input', 'von 144 bis 4320'],
            'visador?height=99999&audio=1' => [422, 'invalid_input', 'von 144 bis 4320'],
            'visador?height=720' => [422, 'invalid_input', '„audio“'],
            'visador?height=720&audio=ja' => [422, 'invalid_input', '„audio“'],
        ];
        foreach ($cases as $path => [$status, $code, $text]) {
            $error = json_decode($this->lastText($path), true);
            self::assertSame($status, $this->client->getResponse()->getStatusCode(), $path);
            self::assertSame($code, $error['error']['code'], $path);
            self::assertStringContainsString($text, $error['error']['message'], $path);
        }

        $this->json('PATCH', '/api/stations/visador/video', ['enabled' => false]);
        $error = json_decode($this->lastText('visador?height=720&audio=1'), true);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertSame('video_off', $error['error']['code']);
        self::assertStringContainsString('ausgeschaltet', $error['error']['message']);

        // Nur die Annahme bekommt den Plan.
        $this->client->request('GET', '/api/internal/video/transcode/visador?height=720&audio=1', server: ['HTTP_AUTHORIZATION' => 'Bearer dev-balancer-token']);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testOnlyTheTranscoderReadsTheIncomingPicture(): void
    {
        $this->channel();
        $read = ['action' => 'read', 'path' => 'live/visador', 'protocol' => 'rtsp', 'ip' => '127.0.0.1', 'user' => '', 'password' => '', 'token' => '', 'query' => ''];

        // Die Kodierung läuft in der Annahme und liest dort über RTSP von der eigenen Adresse.
        foreach (['127.0.0.1', '127.0.0.9', '::1'] as $ip) {
            $this->json('POST', '/api/internal/video/auth', ['ip' => $ip] + $read, self::INGEST);
            $this->assertStatus(200, $ip);
        }
        // Von außen liest niemand, auch nicht mit dem Schlüssel des Senders, und über keinen anderen Weg.
        $key = $this->json('POST', '/api/stations/visador/video/key')['key'];
        $denied = [['ip' => '203.0.113.9'], ['ip' => '172.18.0.5'], ['ip' => ''], ['ip' => '203.0.113.9', 'password' => $key], ['ip' => '203.0.113.9', 'token' => $key]];
        foreach (['rtmp', 'srt', 'hls', 'webrtc', ''] as $protocol) {
            $denied[] = ['protocol' => $protocol];
        }
        foreach ($denied as $case) {
            $error = $this->json('POST', '/api/internal/video/auth', $case + $read, self::INGEST);
            $this->assertStatus(403, (string) json_encode($case));
            self::assertSame('video_action_denied', $error['error']['code']);
        }
    }

    public function testIngestReportsWhoIsOnAir(): void
    {
        $this->channel();
        $this->createStation('wismar', 'wismar.fm');
        $this->json('POST', '/api/stations/wismar/video/key');
        $this->json('PATCH', '/api/stations/wismar/video', ['enabled' => true]);

        foreach (['visador' => 'rtmp', 'wismar' => 'srt'] as $slug => $protocol) {
            $this->json('POST', '/api/internal/video/events', ['station' => $slug, 'type' => 'video_connected', 'data' => ['protocol' => $protocol, 'height' => '1080']], self::INGEST);
            $this->assertStatus(204);
        }
        self::assertSame([true, 'rtmp'], [$this->json('GET', '/api/stations/visador/video')['connected'], $this->json('GET', '/api/stations/visador/video')['protocol']]);
        self::assertSame('srt', $this->json('GET', '/api/stations/wismar/video')['protocol']);

        $this->json('POST', '/api/internal/video/events', ['station' => 'visador', 'type' => 'video_disconnected'], self::INGEST);
        $this->assertStatus(204);
        self::assertFalse($this->json('GET', '/api/stations/visador/video')['connected']);
        self::assertTrue($this->json('GET', '/api/stations/wismar/video')['connected']);

        // Doppelte Meldungen ändern nichts und stehen nicht zweimal im Verlauf.
        $this->json('POST', '/api/internal/video/events', ['station' => 'wismar', 'type' => 'video_connected', 'data' => ['protocol' => 'rtmp']], self::INGEST);
        $this->assertStatus(204);
        self::assertSame('srt', $this->json('GET', '/api/stations/wismar/video')['protocol']);

        // Startet die Annahme neu, sendet niemand mehr über sie.
        $this->json('POST', '/api/internal/video/events', ['type' => 'ingest_started'], self::INGEST);
        $this->assertStatus(204);
        self::assertFalse($this->json('GET', '/api/stations/wismar/video')['connected']);
        $events = $this->service(EntityManagerInterface::class)->getConnection()->fetchFirstColumn(
            "SELECT s.slug || ' ' || e.type FROM source_events e JOIN stations s ON s.id = e.station_id WHERE e.type LIKE 'video_%' ORDER BY e.id",
        );
        self::assertSame(['visador video_connected', 'wismar video_connected', 'visador video_disconnected', 'wismar video_disconnected'], $events);
        $this->json('POST', '/api/internal/video/events', ['station' => 'gibt-es-nicht', 'type' => 'video_connected'], self::INGEST);
        $this->assertStatus(404);

        // Die Annahme meldet nur, was zu Video gehört, und nur sie meldet es.
        $this->json('POST', '/api/internal/video/events', ['station' => 'visador', 'type' => 'source_connected'], self::INGEST);
        $this->assertStatus(422);
        $this->json('POST', '/api/internal/video/events', ['station' => 'visador', 'type' => 'video_connected'], ['Authorization' => 'Bearer dev-balancer-token']);
        $this->assertStatus(403);
        $this->json('POST', '/api/internal/encoder/events', ['station' => 'visador', 'type' => 'video_connected'], ['Authorization' => 'Bearer dev-encoder-token']);
        $this->assertStatus(422);
    }

    /** @param list<string>|null $ladder */
    private function channel(?array $ladder = null): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->json('POST', '/api/stations/visador/video/key');
        $this->json('PATCH', '/api/stations/visador/video', ['enabled' => true] + ($ladder === null ? [] : ['ladder' => $ladder]));
        $this->assertStatus(200);
    }

    /** @return list<string> Argumente für ffmpeg, eines je Zeile */
    private function plan(string $path): array
    {
        $text = $this->lastText($path);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $text);
        self::assertStringStartsWith('text/plain', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringEndsWith("\n", $text);

        return explode("\n", rtrim($text, "\n"));
    }

    private function lastText(string $path): string
    {
        $this->client->request('GET', '/api/internal/video/transcode/'.$path, server: ['HTTP_AUTHORIZATION' => self::INGEST['Authorization']]);

        return (string) $this->client->getResponse()->getContent();
    }

    /** @param list<string> $args */
    private static function after(array $args, string $name): string
    {
        $index = array_search($name, $args, true);
        self::assertIsInt($index, sprintf('Das Argument %s fehlt in: %s', $name, implode(' ', $args)));

        return $args[$index + 1] ?? '';
    }

    /**
     * @param list<string> $args
     *
     * @return list<string>
     */
    private static function all(array $args, string $name): array
    {
        return array_map(static fn (int $index): string => $args[$index + 1] ?? '', array_keys($args, $name, true));
    }
}
