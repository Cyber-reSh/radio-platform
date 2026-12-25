<?php

declare(strict_types=1);

namespace App\Recordings\Presentation;

use App\Accounts\Domain\User;
use App\Recordings\Application\RecordingExcerpts;
use App\Recordings\Application\RecordingMonitor;
use App\Recordings\Application\RecordingPlan;
use App\Recordings\Application\RecordingStore;
use App\Recordings\Application\RecordingTime;
use App\Recordings\Domain\RecordedFile;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Mitschnitt eines Senders: einstellen, nachhören, Ausschnitt holen. Nur für Admins des Senders. */
final readonly class RecordingController
{
    private const BYTES_PER_GB = 1_000_000_000;
    /** Eine Datei endet auf den Rahmen genau und reicht damit fast immer einen Moment über Mitternacht. */
    private const MIDNIGHT_OVERLAP_MS = 1000;
    private const TIME_PATTERN = '~^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})?$~';

    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private RecordingPlan $plan,
        private RecordingStore $store,
        private RecordingMonitor $monitor,
        private RecordingExcerpts $excerpts,
        private SettingsRegistry $settings,
        private AuditRecorder $audit,
        private ClockInterface $clock,
        /** Der Webserver liefert die Dateien selbst aus; PHP prüft nur, wer sie bekommt. */
        private bool $sendfile,
    ) {
    }

    #[Route('/api/stations/{slug}/recording', name: 'api_recording_show', methods: ['GET'])]
    public function show(string $slug): JsonResponse
    {
        return $this->overview($this->access->manage($slug));
    }

    #[Route('/api/stations/{slug}/recording', name: 'api_recording_update', methods: ['PATCH'])]
    public function update(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $input = JsonInput::of($request);
        $enabled = $input->has('enabled') ? $input->bool('enabled', 'Mitschnitt') : $station->isRecordingEnabled();
        $stream = $input->has('stream') ? $input->string('stream', 'Stream des Mitschnitts', false, 40) : $station->recordingStream();
        $days = $input->has('days') ? $input->int('days', 'Aufbewahrung', false, 1, $this->settings->int('recording.max_days')) : $station->recordingDays();
        if ($input->has('stream') && $stream !== null && $station->stream($stream)?->isEnabled() !== true) {
            throw ApiException::invalid(\sprintf('Den Stream „%s“ hat dieser Sender nicht oder er ist ausgeschaltet. Wähle einen Stream aus der Liste.', $stream), ['stream' => 'Stream nicht verfügbar.']);
        }
        $before = [$station->isRecordingEnabled(), $station->recordingStream(), $station->recordingDays()];
        if ($before !== [$enabled, $stream, $days]) {
            $station->configureRecording($enabled, $stream, $days);
            $station->touch($this->clock->now());
            $this->audit->record($user, 'station.recording_changed', 'station', $station->slug(), ['enabled' => $enabled, 'stream' => $stream, 'days' => $days]);
            $this->em->flush();
        }

        return $this->overview($station);
    }

    /** Dateien eines Tages in Ortszeit; `day` als JJJJ-MM-TT. */
    #[Route('/api/stations/{slug}/recordings', name: 'api_recordings_day', methods: ['GET'])]
    public function day(string $slug, Request $request): JsonResponse
    {
        $station = $this->access->manage($slug);
        $value = $request->query->getString('day');
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, RecordingTime::zone());
        if ($day === false || $day->format('Y-m-d') !== $value) {
            throw ApiException::invalid(\sprintf('„%s“ ist kein gültiges Datum. Gib den Tag als JJJJ-MM-TT an, etwa 2026-12-01.', $value), ['day' => 'Datum als JJJJ-MM-TT.']);
        }
        $files = $this->store->files($station->id()->toRfc4122(), RecordingTime::ms($day) + self::MIDNIGHT_OVERLAP_MS, RecordingTime::ms($day->modify('+1 day')));

        return new JsonResponse([
            'day' => $value,
            'files' => array_map(fn (RecordedFile $f): array => [
                'name' => $f->name,
                'from' => RecordingTime::iso($f->startMs),
                'to' => RecordingTime::iso($f->endMs()),
                'bytes' => $f->bytes,
                'codec' => $f->codec,
                'url' => $this->fileUrl($station, $f->name),
            ], $files),
            'gaps' => self::gaps($this->excerpts->gaps($files)),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** Eine Datei zum Anhören, mit Sprungmarken (Range); `download=1` speichert sie. */
    #[Route('/api/stations/{slug}/recordings/{name}', name: 'api_recording_file', methods: ['GET'])]
    public function file(string $slug, string $name, Request $request): Response
    {
        $station = $this->access->manage($slug);
        $file = $this->store->find($station->id()->toRfc4122(), $name)
            ?? throw ApiException::notFound('Diese Datei gibt es im Mitschnitt nicht mehr. Vermutlich ist ihre Aufbewahrung abgelaufen. Lade die Liste des Tages neu.');
        $headers = ['Content-Type' => RecordedFile::CONTENT_TYPES[$file->codec], 'Cache-Control' => 'private, no-cache', 'X-Content-Type-Options' => 'nosniff'];
        if ($request->query->getBoolean('download')) {
            $headers['Content-Disposition'] = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('%s_%s.%s', $station->slug(), RecordingTime::local($file->startMs)->format('Y-m-d_H-i-s'), $file->codec));
        }
        if ($this->sendfile) {
            return new Response('', 200, $headers + ['X-Accel-Redirect' => substr($file->path, \strlen($this->store->directory()))]);
        }

        return new BinaryFileResponse($file->path, 200, $headers, false);
    }

    /** Stellen in den Dateien für einen Ausschnitt; der Browser setzt ihn daraus zusammen. */
    #[Route('/api/stations/{slug}/recording-excerpts', name: 'api_recording_excerpt', methods: ['POST'])]
    public function excerpt(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $input = JsonInput::of($request);
        $from = self::time($input->requiredString('from', 'Beginn', 40), 'from');
        $to = self::time($input->requiredString('to', 'Ende', 40), 'to');
        $excerpt = $this->excerpts->find($station->id()->toRfc4122(), RecordingTime::ms($from), RecordingTime::ms($to));

        $this->audit->record($user, 'recording.excerpt_downloaded', 'station', $station->slug(), ['from' => $from->format(\DATE_ATOM), 'to' => $to->format(\DATE_ATOM)]);
        $this->em->flush();

        return new JsonResponse([
            'filename' => \sprintf('%s_%s_bis_%s.%s', $station->slug(), $from->format('Y-m-d_H-i-s'), $to->format($from->format('Y-m-d') === $to->format('Y-m-d') ? 'H-i-s' : 'Y-m-d_H-i-s'), $excerpt['codec']),
            'content_type' => RecordedFile::CONTENT_TYPES[$excerpt['codec']],
            'bytes' => $excerpt['bytes'],
            'parts' => array_map(fn (array $part): array => ['url' => $this->fileUrl($station, $part['name']), 'from_byte' => $part['from'], 'to_byte' => $part['to'] - 1], $excerpt['parts']),
            'gaps' => self::gaps($excerpt['gaps']),
        ]);
    }

    private function overview(Station $station): JsonResponse
    {
        $id = $station->id()->toRfc4122();
        $usage = $this->store->usage($id);

        return new JsonResponse([
            'enabled' => $station->isRecordingEnabled(),
            // Null: Die Plattform wählt den ersten Stream der Liste.
            'stream' => $station->recordingStream(),
            'streams' => array_map(static fn (StationStream $s): array => [
                'template' => $s->template()->slug(),
                'name' => $s->template()->name(),
                'codec' => $s->template()->codec(),
                'bitrate' => $s->effectiveBitrate(),
                'bytes_per_day' => $s->effectiveBitrate() * 125 * 86400,
            ], $this->plan->candidates($station)),
            'days' => $this->plan->days($station),
            'days_default' => $station->recordingDays() === null,
            'state' => $this->monitor->state($station, $this->clock->now())->toArray(),
            'used_bytes' => $usage->bytes,
            'free_bytes' => $this->store->freeBytes(),
            'oldest_at' => $usage->oldestMs === null ? null : RecordingTime::local($usage->oldestMs)->format(\DATE_ATOM),
            'recorded_days' => $this->store->days($id, RecordingTime::zone()),
            'limits' => [
                'default_days' => $this->settings->int('recording.default_days'),
                'max_days' => $this->settings->int('recording.max_days'),
                'station_max_bytes' => $this->settings->int('recording.station_max_gb') * self::BYTES_PER_GB,
                'min_free_bytes' => $this->settings->int('recording.min_free_gb') * self::BYTES_PER_GB,
                'excerpt_max_minutes' => $this->settings->int('recording.excerpt_max_minutes'),
            ],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    private function fileUrl(Station $station, string $name): string
    {
        return \sprintf('/api/stations/%s/recordings/%s', $station->slug(), $name);
    }

    /** Zeitpunkt aus der Eingabe; ohne Zeitzone gilt die Ortszeit der Plattform. */
    private static function time(string $value, string $field): \DateTimeImmutable
    {
        try {
            $time = preg_match(self::TIME_PATTERN, $value) ? new \DateTimeImmutable($value, RecordingTime::zone()) : null;
        } catch (\Exception) {
            $time = null;
        }
        if ($time === null) {
            throw ApiException::invalid(\sprintf('„%s“ ist keine gültige Uhrzeit mit Datum. Erwartet wird zum Beispiel 2026-12-24T14:05:00.', $value), [$field => 'Datum und Uhrzeit angeben.']);
        }

        return $time->setTimezone(RecordingTime::zone());
    }

    /**
     * @param list<array{int, int}> $gaps
     *
     * @return list<array{from: string, to: string}>
     */
    private static function gaps(array $gaps): array
    {
        return array_map(static fn (array $gap): array => ['from' => RecordingTime::iso($gap[0]), 'to' => RecordingTime::iso($gap[1])], $gaps);
    }
}
