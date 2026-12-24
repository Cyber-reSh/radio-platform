<?php

declare(strict_types=1);

namespace App\Tests\Encoder;

use App\Encoder\Application\FallbackFileProcessor;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class FallbackFileProcessorTest extends ApiTestCase
{
    private string $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->work = sys_get_temp_dir().'/radio-fallback-test-'.bin2hex(random_bytes(4));
        mkdir($this->work);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->work);
        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        if ($station instanceof Station) {
            (new Filesystem())->remove(\dirname($this->service(FallbackFileProcessor::class)->path($station)));
        }
        parent::tearDown();
    }

    public function testFallbackUploadCreatesWav(): void
    {
        $this->requireFfmpeg();
        $this->login($this->createUser());
        $this->createStation('visador');
        $mp3 = $this->work.'/jingle.mp3';
        $this->ffmpeg(['-f', 'lavfi', '-i', 'sine=frequency=440:duration=3', '-c:a', 'libmp3lame', '-b:a', '128k', $mp3]);

        $body = $this->upload(new UploadedFile($mp3, 'Jingle Ersatz.mp3', 'audio/mpeg', null, true));
        $this->assertStatus(200);
        self::assertSame('Jingle Ersatz.mp3', $body['fallback']['name']);
        self::assertStringContainsString('Der Encoder nimmt es spätestens nach 30 Sekunden.', $body['message']);

        $station = $this->em()->getRepository(Station::class)->findOneBy(['slug' => 'visador']);
        self::assertInstanceOf(Station::class, $station);
        $wav = $this->service(FallbackFileProcessor::class)->path($station);
        self::assertFileExists($wav);
        self::assertSame('RIFF', (string) file_get_contents($wav, false, null, 0, 4));
        self::assertGreaterThan(3 * 176_400 - 10_000, filesize($wav));

        $body = $this->json('DELETE', '/api/stations/visador/fallback');
        $this->assertStatus(200);
        self::assertNull($body['fallback']);
        self::assertFileDoesNotExist($wav);
    }

    public function testFallbackUploadRejectsTooLargeFile(): void
    {
        $this->login($this->createUser());
        $this->createStation('visador');
        $this->service(SettingsRegistry::class)->set('encoder.fallback_max_upload_mb', 1, null);
        $big = $this->work.'/gross.mp3';
        file_put_contents($big, random_bytes(1_500_000));

        $body = $this->upload(new UploadedFile($big, 'gross.mp3', 'audio/mpeg', null, true));
        $this->assertStatus(413);
        self::assertSame('fallback_too_large', $body['error']['code']);
        self::assertStringContainsString('höchstens 1 MB', $body['error']['message']);
    }

    public function testUnreadableFileIsRejected(): void
    {
        $this->requireFfmpeg();
        $this->login($this->createUser());
        $this->createStation('visador');
        $text = $this->work.'/notiz.mp3';
        file_put_contents($text, str_repeat('Das ist kein Audio. ', 100));

        $body = $this->upload(new UploadedFile($text, 'notiz.mp3', 'audio/mpeg', null, true));
        $this->assertStatus(422);
        self::assertSame('fallback_unreadable', $body['error']['code']);
    }

    public function testPlaylistFormatsAreRefusedAndTheFormatListIsASetting(): void
    {
        $this->requireFfmpeg();
        $this->login($this->createUser());
        $this->createStation('visador');
        $mp3 = $this->work.'/jingle.mp3';
        $this->ffmpeg(['-f', 'lavfi', '-i', 'sine=frequency=440:duration=3', '-c:a', 'libmp3lame', '-b:a', '128k', $mp3]);
        // Eine ffconcat-Datei verweist auf eine echte Audiodatei im selben Ordner und würde sie sonst einlesen (Issue 66).
        file_put_contents($this->work.'/liste.mp3', "ffconcat version 1.0\nfile 'jingle.mp3'\n");

        $body = $this->upload(new UploadedFile($this->work.'/liste.mp3', 'liste.mp3', 'audio/mpeg', null, true));
        $this->assertStatus(422);
        self::assertSame('fallback_unreadable', $body['error']['code']);

        // Andere Liste: mp3 ist nicht mehr erlaubt, die echte Datei wird abgelehnt.
        $this->service(SettingsRegistry::class)->set('encoder.fallback_formats', ['wav'], null);
        $this->upload(new UploadedFile($mp3, 'jingle.mp3', 'audio/mpeg', null, true));
        $this->assertStatus(422);
        $this->service(SettingsRegistry::class)->set('encoder.fallback_formats', ['mp3'], null);
        $this->upload(new UploadedFile($mp3, 'jingle.mp3', 'audio/mpeg', null, true));
        $this->assertStatus(200);
    }

    public function testStationTeamCannotUpload(): void
    {
        $station = $this->createStation('visador');
        $member = $this->createUser('team@example.org', false);
        $this->addMember($member, $station, 'station_team');
        $this->login($member);
        $file = $this->work.'/x.mp3';
        file_put_contents($file, 'x');

        $this->upload(new UploadedFile($file, 'x.mp3', 'audio/mpeg', null, true));
        $this->assertStatus(403);
    }

    /** @return array<string, mixed> */
    private function upload(UploadedFile $file): array
    {
        $this->client->request('POST', '/api/stations/visador/fallback', [], ['file' => $file], ['HTTP_ACCEPT' => 'application/json']);

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function requireFfmpeg(): void
    {
        if ((new ExecutableFinder())->find('ffmpeg') === null) {
            if (getenv('CI') !== false) {
                self::fail('ffmpeg fehlt im CI-Lauf. Installiere es im Job (apt-get install ffmpeg).');
            }
            self::markTestSkipped('ffmpeg ist nicht installiert.');
        }
    }

    /** @param list<string> $args */
    private function ffmpeg(array $args): void
    {
        $process = new Process(['ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', ...$args]);
        $process->mustRun();
    }
}
