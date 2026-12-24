<?php

declare(strict_types=1);

namespace App\Tests\Encoder;

use App\Encoder\Application\ScriptRenderer;
use App\Encoder\Domain\SourceEvent;
use App\Encoder\Domain\TrackPlay;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Domain\AuditEvent;
use App\Sound\Application\SoundParameters;
use App\Sound\Domain\StationSound;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;

final class InternalApiTest extends ApiTestCase
{
    private const ENCODER = ['Authorization' => 'Bearer dev-encoder-token'];

    public function testInternalApiRejectsMissingOrWrongToken(): void
    {
        $body = $this->json('GET', '/api/internal/encoder/scripts');
        $this->assertStatus(401);
        self::assertSame('invalid_token', $body['error']['code']);
        self::assertStringContainsString('Authorization: Bearer', $body['error']['message']);

        $this->json('GET', '/api/internal/encoder/scripts', null, ['Authorization' => 'Bearer falsches-token-12345']);
        $this->assertStatus(401);

        $this->login($this->createUser());
        $this->json('GET', '/api/internal/encoder/scripts');
        $this->assertStatus(401);

        $body = $this->json('GET', '/api/internal/encoder/scripts', null, ['Authorization' => 'Bearer dev-balancer-token']);
        $this->assertStatus(403);
        self::assertSame('forbidden', $body['error']['code']);
    }

    public function testScriptsListEnabledStationsWithHash(): void
    {
        $this->createStation('visador');
        $this->createStation('wismar', 'wismar.fm')->setEnabled(false);
        $this->em()->flush();

        $body = $this->json('GET', '/api/internal/encoder/scripts', null, self::ENCODER);
        $this->assertStatus(200);
        self::assertCount(1, $body['scripts']);
        self::assertSame('visador', $body['scripts'][0]['station']);
        self::assertSame(ScriptRenderer::hash($body['scripts'][0]['script']), $body['scripts'][0]['hash']);
        self::assertStringContainsString('input.harbor(', $body['scripts'][0]['script']);
    }

    public function testScriptsCarrySoundValuesOutsideTheHash(): void
    {
        $station = $this->createStation('visador');
        $this->service(SettingsRegistry::class)->set('sound.apply_ramp_ms', 750, null);
        $this->json('GET', '/api/internal/encoder/scripts', null, self::ENCODER);
        $raw = (string) $this->client->getResponse()->getContent();
        $first = json_decode($raw, true)['scripts'][0];

        self::assertFalse($first['sound']['active']);
        self::assertSame(750.0, (float) $first['sound']['ramp_ms']);
        self::assertSame((float) SoundParameters::presets()[SoundParameters::initialPreset()]['values']['agc_target'], (float) $first['sound']['on_air']['agc_target']);
        // Liquidsoap liest nur Zahlen mit Nachkommastelle als float.
        self::assertStringContainsString('"input_gain":0.0', $raw);
        self::assertStringContainsString('"active":false', $raw);

        $sound = new StationSound($this->fresh($station), new \DateTimeImmutable('2026-12-16 12:00:00'));
        $sound->setDraft([...$sound->draft(), 'input_gain' => 4.5], new \DateTimeImmutable('2026-12-16 12:01:00'));
        $sound->apply('Test', new \DateTimeImmutable('2026-12-16 12:02:00'));
        $this->em()->persist($sound);
        $this->em()->flush();
        $second = $this->json('GET', '/api/internal/encoder/scripts', null, self::ENCODER)['scripts'][0];

        self::assertSame(4.5, $second['sound']['on_air']['input_gain']);
        self::assertSame($first['hash'], $second['hash'], 'Klangwerte starten den Sender nicht neu.');
    }

    public function testMetadataEventClosesAndOpensTrackPlay(): void
    {
        $this->createStation('visador');
        $this->event('metadata', ['artist' => 'Die Ärzte', 'title' => 'Schrei nach Liebe'], 1_797_000_000);
        $this->event('metadata', [['title', 'Nena - 99 Luftballons'], ['album', 'Nena']], 1_797_000_200);
        $this->event('metadata', [['title', 'Nena - 99 Luftballons']], 1_797_000_210);

        $plays = $this->em()->getRepository(TrackPlay::class)->findBy([], ['startedAt' => 'ASC']);
        self::assertCount(2, $plays);
        self::assertSame('Die Ärzte - Schrei nach Liebe', $plays[0]->rawTitle());
        self::assertEquals(new \DateTimeImmutable('@1797000200'), $plays[0]->endedAt());
        self::assertSame('Nena', $plays[1]->artist());
        self::assertSame('99 Luftballons', $plays[1]->title());
        self::assertNull($plays[1]->endedAt());

        $this->event('source_disconnected', [], 1_797_000_400);
        $this->em()->clear();
        $open = $this->em()->getRepository(TrackPlay::class)->findOneBy(['endedAt' => null]);
        self::assertNull($open);
    }

    /** Ein Fehler im Datenstrom der Quelle kommt als Ereignis an (Issue 3), bevor der Encoder neu startet. */
    public function testStreamErrorEventIsStored(): void
    {
        $this->createStation('visador');
        $this->event('stream_error', [['kind', 'ffmpeg'], ['message', 'Invalid data found when processing input']], 1_797_000_000);

        $events = $this->em()->getRepository(SourceEvent::class)->findBy(['type' => SourceEvent::STREAM_ERROR]);
        self::assertCount(1, $events);
        self::assertSame(['kind' => 'ffmpeg', 'message' => 'Invalid data found when processing input'], $events[0]->data());
    }

    public function testLatin1TitleIsStoredAsUtf8(): void
    {
        $this->createStation('visador');
        $raw = '{"station":"visador","type":"metadata","at":1797000000,"data":[["title","M'."\xF6".'tley Cr'."\xFC".'e - Dr. Feelgood"]]}';
        $this->client->request('POST', '/api/internal/encoder/events', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer dev-encoder-token'], $raw);
        $this->assertStatus(204);

        $play = $this->em()->getRepository(TrackPlay::class)->findOneBy([]);
        self::assertNotNull($play);
        self::assertSame('Mötley Crüe', $play->artist());
        self::assertSame('Dr. Feelgood', $play->title());
    }

    public function testConnectWithAacWhileMp3DeclaredSetsMismatch(): void
    {
        $station = $this->createStation('visador');
        $before = $station->updatedAt();
        $script = $this->service(ScriptRenderer::class)->render($station);
        self::assertStringContainsString('%audio.copy', $script);

        $this->event('source_connected', [['content-type', 'audio/aac'], ['ice-audio-info', 'ice-bitrate=64;ice-channels=2']], 1_797_000_000);
        $this->em()->clear();
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        self::assertTrue($station->sourceFormatMismatch());
        self::assertSame('AAC, 64 kbps', $station->detectedFormat());
        self::assertGreaterThanOrEqual($before->getTimestamp(), $station->updatedAt()->getTimestamp());
        self::assertStringNotContainsString('%audio.copy', $this->service(ScriptRenderer::class)->render($station));
        self::assertNotNull($this->em()->getRepository(AuditEvent::class)->findOneBy(['action' => 'station.source_format_mismatch']));

        $event = $this->em()->getRepository(SourceEvent::class)->findOneBy(['type' => 'source_connected']);
        self::assertNotNull($event);
        self::assertSame('audio/aac', $event->data()['headers']['content-type']);

        $this->event('source_connected', [['content-type', 'audio/mpeg'], ['icy-br', '128']], 1_797_000_100);
        $this->em()->clear();
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        self::assertFalse($station->sourceFormatMismatch());
        self::assertSame('MP3, 128 kbps', $station->detectedFormat());
    }

    public function testBitrateDifferentFromDeclaredCountsAsMismatch(): void
    {
        $this->createStation('visador');
        $this->event('source_connected', [['content-type', 'audio/mpeg'], ['ice-bitrate', '192']], 1_797_000_000);
        $this->em()->clear();

        self::assertTrue($this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador'])?->sourceFormatMismatch());
    }

    /**
     * Issue 148: Eine Bitrate 0 zählt als „keine Angabe“. Das Audio-Info-Feld heißt bei zugespielten Quellen
     * ice-audio-info, bei abgeholten reicht Liquidsoap es als icy-audio-info durch.
     */
    public function testZeroBitrateFallsThroughToAudioInfoUnderBothNames(): void
    {
        $this->createStation('visador');
        $this->event('source_connected', [['icy-br', '0'], ['icy-pub', '0'], ['icy-audio-info', 'ice-samplerate=44100;ice-bitrate=192;ice-channels=2']], 1_797_000_000);
        $this->em()->clear();
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        self::assertSame('192 kbps', $station->detectedFormat());
        self::assertTrue($station->sourceFormatMismatch(), 'Eingetragen sind 128 kbps, die Quelle meldet 192 kbps.');
        self::assertStringNotContainsString('%audio.copy', $this->service(ScriptRenderer::class)->render($station));

        $this->event('source_connected', [['content-type', 'audio/mpeg'], ['ice-bitrate', '0'], ['icy-br', ' 0 '], ['ice-audio-info', 'ice-channels=2;bitrate=128']], 1_797_000_100);
        $this->em()->clear();
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        self::assertSame('MP3, 128 kbps', $station->detectedFormat());
        self::assertFalse($station->sourceFormatMismatch());

        // Die erste brauchbare Angabe gewinnt: Eine echte Zahl in icy-br geht dem Audio-Info-Feld vor.
        $this->event('source_connected', [['icy-br', '96'], ['icy-audio-info', 'ice-bitrate=192']], 1_797_000_200);
        $this->em()->clear();
        self::assertSame('96 kbps', $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador'])?->detectedFormat());
    }

    /** Issue 148: Nennt die Quelle weder Codec noch Bitrate, bleibt das zuletzt erkannte Format stehen. */
    public function testHeadersWithoutFormatKeepTheDetectedFormat(): void
    {
        $this->createStation('visador');
        $this->event('source_connected', [['icy-br', '0'], ['icy-pub', '1'], ['icy-name', 'Quelle'], ['icy-audio-info', 'ice-samplerate=44100;ice-bitrate=0']], 1_797_000_000);
        $this->em()->clear();
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        self::assertNull($station->detectedFormat());
        self::assertFalse($station->sourceFormatMismatch());

        $this->event('source_connected', [['content-type', 'audio/mpeg'], ['icy-br', '192']], 1_797_000_100);
        $this->event('source_connected', [['icy-br', '0'], ['icy-pub', '1']], 1_797_000_200);
        $this->em()->clear();
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        self::assertSame('MP3, 192 kbps', $station->detectedFormat());
        self::assertTrue($station->sourceFormatMismatch());
    }

    public function testUnknownStationAndTypeGetReadableErrors(): void
    {
        $body = $this->json('POST', '/api/internal/encoder/events', ['station' => 'gibtsnicht', 'type' => 'metadata', 'data' => []], self::ENCODER);
        $this->assertStatus(404);
        self::assertStringContainsString('gibtsnicht', $body['error']['message']);

        $this->createStation('visador');
        $body = $this->json('POST', '/api/internal/encoder/events', ['station' => 'visador', 'type' => 'explodiert', 'data' => []], self::ENCODER);
        $this->assertStatus(422);
        self::assertStringContainsString('source_connected', $body['error']['message']);
    }

    public function testFutureTimestampIsClampedToNow(): void
    {
        $this->createStation('visador');
        $this->event('metadata', [['title', 'Zukunft - Morgen']], 4_102_444_800);

        $play = $this->em()->getRepository(TrackPlay::class)->findOneBy([]);
        self::assertNotNull($play);
        self::assertLessThanOrEqual(new \DateTimeImmutable('+1 minute'), $play->startedAt());
    }

    /** @param array<mixed> $data */
    private function event(string $type, array $data, int $at): void
    {
        $this->json('POST', '/api/internal/encoder/events', ['station' => 'visador', 'type' => $type, 'at' => $at, 'data' => $data], self::ENCODER);
        $this->assertStatus(204);
    }
}
