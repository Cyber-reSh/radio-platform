<?php

declare(strict_types=1);

namespace App\Tests\Recordings;

use App\Accounts\Domain\Membership;
use App\Recordings\Application\RecorderReport;
use App\Recordings\Application\RecorderStatus;
use App\Recordings\Application\RecordingStore;
use App\Recordings\Application\StationRecordingReport;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Domain\AuditEvent;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Mitschnitt in der Oberfläche: einschalten, Tag ansehen, Datei anhören, Ausschnitt holen. */
final class RecordingControllerTest extends ApiTestCase
{
    use RecordingDirectory;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation();
        // Die API liest im Ordner aus RECORDINGS_DIR; der Test räumt nur den seines Senders wieder weg.
        rmdir($this->directory);
        $this->directory = $this->service(RecordingStore::class)->directory().'/'.$this->station->id()->toRfc4122();
        $this->login($this->createUser());
    }

    private static function ms(string $time): int
    {
        return (int) (new \DateTimeImmutable($time))->format('Uv');
    }

    /** Datei mit einem Rahmen je Sekunde; jeder Rahmen trägt seine Nummer. */
    private function record(string $from, int $seconds, string $codec = 'mp3'): string
    {
        $writer = $this->service(RecordingStore::class)->create($this->station->id()->toRfc4122(), $codec, self::ms($from));
        for ($i = 0; $i < $seconds; ++$i) {
            $writer->append(\sprintf('%s:%04d;', $codec, $i), 1000);
        }
        $writer->flush();
        $writer->close();

        return basename($writer->path);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $uri, ?array $body = null, int $status = 200): array
    {
        $data = $this->json($method, $uri, $body);
        $this->assertStatus($status);
        self::assertIsArray($data);

        return $data;
    }

    private function url(string $path = ''): string
    {
        return '/api/stations/visador/'.$path;
    }

    public function testOverviewShowsSettingsStorageAndState(): void
    {
        $this->record('2026-12-24T10:00:00Z', 100);
        $data = $this->call('GET', $this->url('recording'));

        self::assertFalse($data['enabled']);
        self::assertNull($data['stream']);
        self::assertSame(42, $data['days']);
        self::assertSame(['mp3', 'aac-high', 'aac-low'], array_column($data['streams'], 'template'));
        // 128 kbit/s sind 1,38 GB am Tag.
        self::assertSame(1_382_400_000, $data['streams'][0]['bytes_per_day']);
        self::assertSame(100, $data['limits']['max_days']);
        self::assertSame(100_000_000_000, $data['limits']['station_max_bytes']);
        // 100 Rahmen zu 9 Byte und 8 Byte Index je Sekunde.
        self::assertSame(900 + 800, $data['used_bytes']);
        self::assertSame('2026-12-24T11:00:00+01:00', $data['oldest_at']);
        self::assertSame(['2026-12-24'], $data['recorded_days']);
        self::assertSame('off', $data['state']['key']);
        self::assertGreaterThan(0, $data['free_bytes']);
    }

    public function testSwitchingOnIsStoredAndAudited(): void
    {
        $data = $this->call('PATCH', $this->url('recording'), ['enabled' => true, 'stream' => 'aac-low', 'days' => 90]);

        self::assertTrue($data['enabled']);
        self::assertSame('aac-low', $data['stream']);
        self::assertSame(90, $data['days']);
        $this->em()->clear();
        $station = $this->em()->find(Station::class, $this->station->id());
        self::assertTrue($station?->isRecordingEnabled());
        $event = $this->em()->getRepository(AuditEvent::class)->findOneBy(['action' => 'station.recording_changed']);
        self::assertNotNull($event);

        // Leer heißt: Vorgabe der Plattform.
        $data = $this->call('PATCH', $this->url('recording'), ['enabled' => true, 'stream' => null, 'days' => null]);
        self::assertNull($data['stream']);
        self::assertSame(42, $data['days']);
        self::assertTrue($data['days_default']);
    }

    public function testWrongInputNamesTheField(): void
    {
        $error = $this->call('PATCH', $this->url('recording'), ['enabled' => true, 'days' => 101], 422);
        self::assertStringContainsString('100', $error['error']['fields']['days']);
        $error = $this->call('PATCH', $this->url('recording'), ['enabled' => true, 'stream' => 'flac'], 422);
        self::assertArrayHasKey('stream', $error['error']['fields']);
    }

    /** @return iterable<string, array{string, string, array<string, mixed>|null}> */
    public static function protectedCalls(): iterable
    {
        yield 'Übersicht' => ['GET', 'recording', null];
        yield 'Einstellung' => ['PATCH', 'recording', ['enabled' => true]];
        yield 'Tag' => ['GET', 'recordings?day=2026-12-24', null];
        yield 'Datei' => ['GET', 'recordings/1798106400000.mp3', null];
        yield 'Ausschnitt' => ['POST', 'recording-excerpts', ['from' => '2026-12-24T10:00:00Z', 'to' => '2026-12-24T10:01:00Z']];
    }

    /** @param array<string, mixed>|null $body */
    #[\PHPUnit\Framework\Attributes\DataProvider('protectedCalls')]
    public function testOnlyAdminsOfTheStationGetIn(string $method, string $path, ?array $body): void
    {
        $this->record('2026-12-24T10:00:00Z', 60);
        $editor = $this->createUser('team@example.org', false);
        $this->addMember($editor, $this->station, Membership::ROLE_STATION_TEAM);
        $this->login($editor);

        $this->call($method, $this->url($path), $body, 403);
    }

    public function testDayListsFilesAndGaps(): void
    {
        // 23:30 bis 00:30 Uhr deutscher Zeit, dann eine Lücke von zehn Minuten.
        $first = $this->record('2026-12-23T22:30:00Z', 3600);
        $second = $this->record('2026-12-23T23:40:00Z', 1200);
        $this->record('2026-12-25T10:00:00Z', 60);

        $data = $this->call('GET', $this->url('recordings?day=2026-12-24'));

        self::assertSame([$first, $second], array_column($data['files'], 'name'));
        self::assertSame('2026-12-23T23:30:00.000+01:00', $data['files'][0]['from']);
        self::assertSame('2026-12-24T00:30:00.000+01:00', $data['files'][0]['to']);
        self::assertSame('/api/stations/visador/recordings/'.$first, $data['files'][0]['url']);
        self::assertSame([['from' => '2026-12-24T00:30:00.000+01:00', 'to' => '2026-12-24T00:40:00.000+01:00']], $data['gaps']);

        self::assertSame([], $this->call('GET', $this->url('recordings?day=2026-12-01'))['files']);
        $this->call('GET', $this->url('recordings?day=gestern'), null, 422);
    }

    /** Eine Datei endet auf den Rahmen genau, also oft Sekundenbruchteile nach Mitternacht. */
    public function testFileOfTheEveningBeforeStaysInItsDay(): void
    {
        $this->record('2026-12-23T22:00:00.500Z', 3600);
        $own = $this->record('2026-12-23T23:00:00.500Z', 60);

        self::assertSame([$own], array_column($this->call('GET', $this->url('recordings?day=2026-12-24'))['files'], 'name'));
    }

    public function testFileCanBePlayedInParts(): void
    {
        $name = $this->record('2026-12-24T10:00:00Z', 60);
        $this->client->request('GET', $this->url('recordings/'.$name), server: ['HTTP_RANGE' => 'bytes=9-17']);
        $response = $this->client->getResponse();

        self::assertSame(206, $response->getStatusCode());
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame('audio/mpeg', $response->headers->get('Content-Type'));
        self::assertSame('bytes 9-17/540', $response->headers->get('Content-Range'));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));

        $this->client->request('GET', $this->url('recordings/'.$name.'?download=1'));
        self::assertStringContainsString('attachment; filename=visador_2026-12-24_11-00-00.mp3', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    public function testUnknownFileExplainsWhatToDo(): void
    {
        $error = $this->call('GET', $this->url('recordings/1798106400000.mp3'), null, 404);
        self::assertStringContainsString('Aufbewahrung', $error['error']['message']);
    }

    public function testExcerptNamesThePartsOfTheFiles(): void
    {
        $first = $this->record('2026-12-24T10:00:00Z', 3600);
        $second = $this->record('2026-12-24T11:00:00Z', 3600);

        $data = $this->call('POST', $this->url('recording-excerpts'), ['from' => '2026-12-24T11:59:30+01:00', 'to' => '2026-12-24T12:00:20+01:00']);

        self::assertSame([
            ['url' => '/api/stations/visador/recordings/'.$first, 'from_byte' => 3570 * 9, 'to_byte' => 3600 * 9 - 1],
            ['url' => '/api/stations/visador/recordings/'.$second, 'from_byte' => 0, 'to_byte' => 20 * 9 - 1],
        ], $data['parts']);
        self::assertSame(50 * 9, $data['bytes']);
        self::assertSame('audio/mpeg', $data['content_type']);
        self::assertSame('visador_2026-12-24_11-59-30_bis_12-00-20.mp3', $data['filename']);
        self::assertSame([], $data['gaps']);
        self::assertNotNull($this->em()->getRepository(AuditEvent::class)->findOneBy(['action' => 'recording.excerpt_downloaded']));
    }

    public function testExcerptWithGapSaysSo(): void
    {
        $this->record('2026-12-24T10:00:00Z', 600);
        $this->record('2026-12-24T10:15:00Z', 600);

        $data = $this->call('POST', $this->url('recording-excerpts'), ['from' => '2026-12-24T10:05:00Z', 'to' => '2026-12-24T10:20:00Z']);

        self::assertCount(2, $data['parts']);
        self::assertSame([['from' => '2026-12-24T11:10:00.000+01:00', 'to' => '2026-12-24T11:15:00.000+01:00']], $data['gaps']);
    }

    public function testExcerptsThatCannotBeBuiltAreExplained(): void
    {
        $this->record('2026-12-24T10:00:00Z', 600);
        $this->record('2026-12-24T10:10:00Z', 600, 'aac');
        $try = fn (string $from, string $to): string => $this->call('POST', $this->url('recording-excerpts'), ['from' => $from, 'to' => $to], 422)['error']['message'];

        self::assertStringContainsString('keinen Mitschnitt', $try('2026-12-24T12:00:00Z', '2026-12-24T12:10:00Z'));
        self::assertStringContainsString('nach dem Beginn', $try('2026-12-24T10:05:00Z', '2026-12-24T10:05:00Z'));
        self::assertStringContainsString('180 Minuten', $try('2026-12-24T10:00:00Z', '2026-12-24T13:00:01Z'));
        self::assertStringContainsString('11:10:00', $try('2026-12-24T10:05:00Z', '2026-12-24T10:15:00Z'));
        self::assertStringContainsString('Uhrzeit', $try('gestern', '2026-12-24T10:15:00Z'));
    }

    public function testStateFollowsTheService(): void
    {
        $this->station->configureRecording(true, null, null);
        $this->em()->flush();
        $status = $this->service(RecorderStatus::class);
        $now = new \DateTimeImmutable();
        $id = $this->station->id()->toRfc4122();
        $report = static fn (string $state, ?string $message = null, ?\DateTimeImmutable $at = null): RecorderReport => new RecorderReport($at ?? $now, $state === 'paused', 1, [
            $id => new StationRecordingReport($state, 'mp3', '/visador/mp3', $now, $message),
        ]);

        $status->write($report('recording'));
        self::assertSame('recording', $this->call('GET', $this->url('recording'))['state']['key']);

        $status->write($report('waiting', 'Icecast kennt den Stream gerade nicht.'));
        $state = $this->call('GET', $this->url('recording'))['state'];
        self::assertSame('waiting', $state['key']);
        self::assertSame('Icecast kennt den Stream gerade nicht.', $state['message']);

        $status->write($report('paused', 'Zu wenig Platz.'));
        self::assertSame('paused', $this->call('GET', $this->url('recording'))['state']['key']);

        $status->write($report('recording', at: $now->modify('-10 minutes')));
        $state = $this->call('GET', $this->url('recording'))['state'];
        self::assertSame('silent', $state['key']);
        self::assertStringContainsString('meldet sich seit', $state['message']);

        $status->write(new RecorderReport($now, false, 1, []));
        self::assertSame('starting', $this->call('GET', $this->url('recording'))['state']['key']);
        unlink(\dirname($this->directory).'/status.json');
    }

    public function testSettingsApplyToExcerpts(): void
    {
        $this->service(SettingsRegistry::class)->set('recording.excerpt_max_minutes', 5, null);
        $this->record('2026-12-24T10:00:00Z', 600);

        $error = $this->call('POST', $this->url('recording-excerpts'), ['from' => '2026-12-24T10:00:00Z', 'to' => '2026-12-24T10:06:00Z'], 422);
        self::assertStringContainsString('5 Minuten', $error['error']['message']);
    }
}
