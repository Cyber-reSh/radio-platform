<?php

declare(strict_types=1);

namespace App\Tests\Video;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Domain\AuditEvent;
use App\Tests\Support\ApiTestCase;
use App\Video\Domain\VideoChannel;

/** Annahme von Video: MediaMTX fragt bei jeder Anmeldung, ob der Streamschlüssel zum Pfad des Senders passt. */
final class IngestAuthTest extends ApiTestCase
{
    /** So meldet sich MediaMTX an: Zugangsdaten aus der Adresse in authHTTPAddress. */
    private const INGEST = ['Authorization' => 'Basic dmlkZW86ZGV2LXZpZGVvLWluZ2VzdC10b2tlbg=='];

    public function testValidKeyIsAccepted(): void
    {
        $key = $this->channelWithKey();

        // RTMP mit ?token=…, RTMP mit ?user=…&pass=…, SRT mit streamid=publish:live/visador:key:<Schlüssel>.
        foreach ([['token' => $key, 'protocol' => 'rtmp'], ['user' => 'visador', 'password' => $key, 'protocol' => 'rtmp'], ['user' => 'key', 'password' => $key, 'token' => $key, 'protocol' => 'srt']] as $given) {
            $this->ask($given);
            $this->assertStatus(200, json_encode($given, \JSON_THROW_ON_ERROR));
        }
        // Programme mit nur einem Feld für den Schlüssel hängen ihn als ?key=… an den Pfad.
        $this->ask(['query' => 'key='.$key]);
        $this->assertStatus(200);
    }

    public function testWrongOrMissingKeyIsRejectedWithItsReason(): void
    {
        $this->channelWithKey();

        $missing = $this->ask([]);
        $this->assertStatus(401);
        self::assertSame('video_key_missing', $missing['error']['code']);
        self::assertStringContainsString('Streamschlüssel', $missing['error']['message']);

        $wrong = $this->ask(['token' => 'ein-falscher-schluessel']);
        $this->assertStatus(401);
        self::assertSame('video_key_invalid', $wrong['error']['code']);
        // Der Sender sieht den Grund in der Oberfläche, denn das Sendeprogramm zeigt nur „Verbindung fehlgeschlagen“.
        $state = $this->json('GET', '/api/stations/visador/video');
        self::assertSame('video_key_invalid', $state['last_rejected']['code']);
        self::assertStringContainsString('passt nicht', $state['last_rejected']['message']);
    }

    public function testRotatedKeyIsRejectedImmediately(): void
    {
        $old = $this->channelWithKey();
        $new = $this->json('POST', '/api/stations/visador/video/key')['key'];
        $this->assertStatus(200);
        self::assertNotSame($old, $new);

        $this->ask(['token' => $old]);
        $this->assertStatus(401);
        $this->ask(['token' => $new]);
        $this->assertStatus(200);
        self::assertCount(2, $this->em()->getRepository(AuditEvent::class)->findBy(['action' => 'video.key_changed']));
    }

    public function testForeignPathIsRejected(): void
    {
        $visador = $this->channelWithKey();
        $this->createStation('wismar', 'wismar.fm');
        $wismar = $this->json('POST', '/api/stations/wismar/video/key')['key'];
        $this->json('PATCH', '/api/stations/wismar/video', ['enabled' => true]);
        $this->assertStatus(200);

        // Der Schlüssel von wismar.fm auf dem Pfad von Visador und umgekehrt.
        $error = $this->ask(['token' => $wismar, 'protocol' => 'srt']);
        $this->assertStatus(401);
        // Die Antwort verrät nicht, dass der Schlüssel zu einem anderen Sender gehört.
        self::assertSame('video_key_invalid', $error['error']['code']);
        $this->ask(['token' => $visador, 'path' => 'live/wismar']);
        $this->assertStatus(401);

        $events = $this->em()->getRepository(AuditEvent::class)->findBy(['action' => 'video.foreign_key_rejected'], ['createdAt' => 'ASC', 'id' => 'ASC']);
        self::assertCount(2, $events);
        self::assertSame(['visador', 'wismar'], array_map(static fn (AuditEvent $e): ?string => $e->toArray(null)['subject_id'], $events));
        self::assertSame(['key_of' => 'wismar', 'protocol' => 'srt'], $events[0]->data());

        // Ein Schlüssel, den niemand hat, füllt das Audit nicht.
        $this->ask(['token' => 'ein-falscher-schluessel']);
        self::assertCount(2, $this->em()->getRepository(AuditEvent::class)->findBy(['action' => 'video.foreign_key_rejected']));

        // Pfade außerhalb von live/<kürzel> gehören niemandem.
        foreach (['visador', 'live/visador/zwei', 'live/Visador', 'live/', 'other/visador', 'live/gibt-es-nicht'] as $path) {
            $error = $this->ask(['token' => $visador, 'path' => $path]);
            $this->assertStatus(403, $path);
            self::assertSame('video_path_unknown', $error['error']['code'], $path);
        }
    }

    public function testKeyIsShownOnce(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $before = $this->json('GET', '/api/stations/visador/video');
        self::assertFalse($before['key_set']);
        self::assertFalse($before['enabled']);

        $created = $this->json('POST', '/api/stations/visador/video/key');
        $this->assertStatus(200);
        $key = $created['key'];
        self::assertMatchesRegularExpression('~^[A-Za-z0-9]{40}$~', $key);
        self::assertSame('rtmp://ingest.radio.localhost:1935/live/visador?token='.$key, $created['ingest']['rtmp']['url']);
        self::assertSame('rtmp://ingest.radio.localhost:1935/live', $created['ingest']['rtmp']['server']);
        self::assertSame('visador?token='.$key, $created['ingest']['rtmp']['stream_key']);
        self::assertSame('srt://ingest.radio.localhost:8890?streamid=publish:live/visador:key:'.$key, $created['ingest']['srt']['url']);
        self::assertStringContainsString('nur jetzt', $created['message']);

        // Danach nennt die Steuerung den Schlüssel nie wieder: Gespeichert ist nur sein Hash.
        $after = $this->json('GET', '/api/stations/visador/video');
        self::assertTrue($after['key_set']);
        self::assertStringNotContainsString($key, json_encode($after, \JSON_THROW_ON_ERROR));
        self::assertSame('rtmp://ingest.radio.localhost:1935/live/visador?token=<Schlüssel>', $after['ingest']['rtmp']['url']);
        $channel = $this->em()->getRepository(VideoChannel::class)->findOneBy([]) ?? self::fail('Kanal fehlt');
        self::assertSame(hash('sha256', $key), $channel->keyHash());
        self::assertStringNotContainsString($key, json_encode($this->em()->getConnection()->fetchAllAssociative('SELECT * FROM video_channels'), \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($key, json_encode($this->em()->getConnection()->fetchAllAssociative('SELECT data FROM audit_events'), \JSON_THROW_ON_ERROR));
    }

    public function testChannelThatIsOffRejectsEvenTheRightKey(): void
    {
        $key = $this->channelWithKey();
        $this->json('PATCH', '/api/stations/visador/video', ['enabled' => false]);
        $this->assertStatus(200);

        $error = $this->ask(['token' => $key]);
        $this->assertStatus(403);
        self::assertSame('video_off', $error['error']['code']);
        self::assertStringContainsString('ausgeschaltet', $error['error']['message']);
    }

    public function testOnlySendingIsAllowed(): void
    {
        $key = $this->channelWithKey();
        foreach (['read', 'playback', 'api', 'metrics', 'pprof', ''] as $action) {
            $error = $this->ask(['token' => $key, 'action' => $action]);
            $this->assertStatus(403, $action);
            self::assertSame('video_action_denied', $error['error']['code'], $action);
        }
    }

    public function testOnlyTheIngestMayAsk(): void
    {
        $key = $this->channelWithKey();
        $body = ['action' => 'publish', 'path' => 'live/visador', 'token' => $key, 'protocol' => 'rtmp'];

        $this->json('POST', '/api/internal/video/auth', $body);
        $this->assertStatus(401);
        // Das Token eines anderen Dienstes reicht nicht, auch nicht unter dem Namen der Annahme.
        $this->json('POST', '/api/internal/video/auth', $body, ['Authorization' => 'Bearer dev-balancer-token']);
        $this->assertStatus(403);
        $this->json('POST', '/api/internal/video/auth', $body, ['Authorization' => 'Basic '.base64_encode('video:dev-balancer-token')]);
        $this->assertStatus(401);
        $this->json('POST', '/api/internal/video/auth', $body, ['Authorization' => 'Basic '.base64_encode('balancer:dev-video-ingest-token')]);
        $this->assertStatus(401);
        $this->json('POST', '/api/internal/video/auth', $body, ['Authorization' => 'Bearer dev-video-ingest-token']);
        $this->assertStatus(200);
        $this->json('POST', '/api/internal/video/auth', $body, self::INGEST);
        $this->assertStatus(200);
    }

    public function testAuthAnswersWithinLimitWhenDatabaseIsSlow(): void
    {
        // Der Test läuft in einer Transaktion. Sie darf die Tabelle der Kanäle bis hierher nicht berührt haben, sonst
        // wartete die zweite Verbindung auf den Test und der Test auf sie. Deshalb gibt es hier noch keinen Kanal.
        $this->login($this->createUser());
        $this->createStation();
        $this->service(SettingsRegistry::class)->set('video.auth_timeout_ms', 300, null);

        // Eine zweite Verbindung hält die Tabelle fest, wie es eine hängende Wartung täte.
        $params = $this->em()->getConnection()->getParams();
        $blocker = new \PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $params['host'] ?? 'localhost', $params['port'] ?? 5432, $params['dbname'] ?? ''), (string) ($params['user'] ?? ''), (string) ($params['password'] ?? ''), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $blocker->exec("SET lock_timeout = '3s'");
        $blocker->exec('BEGIN');
        $blocker->exec('LOCK TABLE video_channels IN ACCESS EXCLUSIVE MODE');
        try {
            $started = microtime(true);
            $error = $this->ask(['token' => 'irgendein-schluessel']);
            $elapsed = microtime(true) - $started;
        } finally {
            $blocker->exec('ROLLBACK');
        }

        $this->assertStatus(503);
        self::assertSame('video_auth_slow', $error['error']['code']);
        self::assertStringContainsString('300 Millisekunden', $error['error']['message']);
        self::assertGreaterThan(0.25, $elapsed, 'Die Abfrage hat gar nicht gewartet: Der Test hält die Tabelle nicht fest.');
        self::assertLessThan(2.0, $elapsed);

        // Danach antwortet die Datenbank wieder, und die Frist der Anmeldung gilt nur für die Anmeldung.
        $error = $this->ask(['token' => 'irgendein-schluessel']);
        $this->assertStatus(403);
        self::assertSame('video_off', $error['error']['code']);
        self::assertNotSame('300ms', $this->em()->getConnection()->fetchOne('SHOW statement_timeout'));
    }

    public function testLadderOfTheChannelIsChecked(): void
    {
        $this->channelWithKey();
        $state = $this->json('GET', '/api/stations/visador/video');
        self::assertNull($state['ladder']);
        self::assertSame(['1080:6000', '720:3000', '480:1200'], $state['platform_ladder']);

        $state = $this->json('PATCH', '/api/stations/visador/video', ['ladder' => ['720:2500']]);
        $this->assertStatus(200);
        self::assertSame(['720:2500'], $state['ladder']);

        foreach ([['720'], ['8000:3000'], ['720:20'], ['720:2500', '720:1500'], [], 'hoch'] as $ladder) {
            $error = $this->json('PATCH', '/api/stations/visador/video', ['ladder' => $ladder]);
            $this->assertStatus(422, json_encode($ladder, \JSON_THROW_ON_ERROR));
            self::assertArrayHasKey('ladder', $error['error']['fields']);
        }
        // null heißt: die Leiter der Plattform.
        self::assertNull($this->json('PATCH', '/api/stations/visador/video', ['ladder' => null])['ladder']);
        $this->service(SettingsRegistry::class)->set('video.ladder', ['540:1800'], null);
        self::assertSame(['540:1800'], $this->json('GET', '/api/stations/visador/video')['platform_ladder']);
    }

    public function testVideoNeedsAKeyBeforeItIsTurnedOn(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $error = $this->json('PATCH', '/api/stations/visador/video', ['enabled' => true]);
        $this->assertStatus(422);
        self::assertStringContainsString('Streamschlüssel', $error['error']['message']);
    }

    public function testConnectionStateFollowsTheIngest(): void
    {
        $this->channelWithKey();
        $encoder = ['Authorization' => 'Bearer dev-encoder-token'];
        self::assertFalse($this->json('GET', '/api/stations/visador/video')['connected']);

        $this->json('POST', '/api/internal/encoder/events', ['station' => 'visador', 'type' => 'video_connected', 'data' => ['protocol' => 'srt', 'video' => 'H264 1920x1080', 'audio' => 'MPEG-4 Audio']], $encoder);
        $this->assertStatus(204);
        $state = $this->json('GET', '/api/stations/visador/video');
        self::assertTrue($state['connected']);
        self::assertSame('srt', $state['protocol']);
        self::assertNotNull($state['connected_at']);

        $this->json('POST', '/api/internal/encoder/events', ['station' => 'visador', 'type' => 'video_disconnected'], $encoder);
        $this->assertStatus(204);
        self::assertFalse($this->json('GET', '/api/stations/visador/video')['connected']);
    }

    /** Legt Konto, Sender und einen eingeschalteten Videokanal an und liefert dessen Schlüssel. */
    private function channelWithKey(): string
    {
        $this->login($this->createUser());
        $this->createStation();
        $key = $this->json('POST', '/api/stations/visador/video/key')['key'];
        $this->json('PATCH', '/api/stations/visador/video', ['enabled' => true]);
        $this->assertStatus(200);

        return $key;
    }

    /**
     * Fragt wie MediaMTX. Ohne weitere Angaben: senden per RTMP auf dem Pfad von Visador, ohne Schlüssel.
     *
     * @param array<string, string> $given
     *
     * @return array<string, mixed>
     */
    private function ask(array $given): array
    {
        $answer = $this->json('POST', '/api/internal/video/auth', $given + [
            'ip' => '203.0.113.7', 'user' => '', 'password' => '', 'token' => '', 'action' => 'publish', 'path' => 'live/visador',
            'protocol' => 'rtmp', 'id' => '63df41cf-47d4-4845-b2fa-fb1402c39ac9', 'query' => '', 'userAgent' => 'FMLE/3.0 (compatible; Lavf61.7.103)',
        ], self::INGEST);

        return \is_array($answer) ? $answer : [];
    }
}
