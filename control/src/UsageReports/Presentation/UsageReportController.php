<?php

declare(strict_types=1);

namespace App\UsageReports\Presentation;

use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Application\DateRange;
use App\Shared\Presentation\Csv;
use App\Shared\Presentation\DateRangeQuery;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use App\UsageReports\Application\RecordingFields;
use App\UsageReports\Application\UsageReport;
use App\UsageReports\Domain\TrackDetails;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Sendemeldung für GEMA und GVL als Übersicht und CSV. Zeitraum in Ortszeit, `to` einschließlich; ohne Angabe der
 * laufende Monat. Lesen darf das Team des Senders, Angaben zu Titeln trägt der Sender-Admin nach.
 */
final readonly class UsageReportController
{
    public function __construct(
        private StationAccess $access,
        private UsageReport $report,
        private SettingsRegistry $settings,
        private EntityManagerInterface $em,
        private Connection $db,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/stations/{slug}/usage-report', name: 'api_usage_report', methods: ['GET'])]
    public function show(string $slug, Request $request): JsonResponse
    {
        $station = $this->access->view($slug);
        $range = $this->range($request);
        $summary = $this->report->summary($station, $range);
        $summary['gaps']['rows'] = array_map(static fn (array $gap): array => [
            'from' => self::time($gap['from'])->format(\DATE_ATOM),
            'to' => self::time($gap['to'])->format(\DATE_ATOM),
            'seconds' => $gap['to'] - $gap['from'],
            'reasons' => $gap['reasons'],
            'title' => $gap['title'],
        ], $summary['gaps']['rows']);

        return new JsonResponse(self::head($station, $range) + $summary);
    }

    /** Titel mit ihren Angaben (show: open, all, spoken; search: Text in Titel oder Angaben). */
    #[Route('/api/stations/{slug}/usage-report/titles', name: 'api_usage_report_titles', methods: ['GET'])]
    public function titles(string $slug, Request $request): JsonResponse
    {
        $station = $this->access->view($slug);
        $range = $this->range($request);
        $show = $request->query->getString('show', UsageReport::SHOW_OPEN);
        if (!\in_array($show, UsageReport::SHOWS, true)) {
            throw ApiException::invalid(\sprintf('Die Auswahl „%s“ gibt es nicht. Möglich sind: %s.', $show, implode(', ', UsageReport::SHOWS)), ['show' => 'Unbekannte Auswahl.']);
        }
        $rows = $this->report->titles($station, $range, $show, $request->query->getString('search'));

        return new JsonResponse(self::head($station, $range) + [
            'show' => $show,
            'total' => \count($rows),
            'rows' => array_map(static fn (array $row): array => [
                'raw_title' => $row['title']->rawTitle,
                ...array_map(static fn (string $field): ?string => $row['fields'][$field] ?? null, array_combine(TrackDetails::FIELDS, TrackDetails::FIELDS)),
                'added' => (object) $row['title']->added,
                'is_music' => $row['title']->isMusic,
                'missing' => $row['missing'],
                'broadcasts' => $row['title']->broadcasts,
                'played_seconds' => $row['title']->playedSeconds,
            ], \array_slice($rows, 0, $this->settings->int('usage_reports.rows_max'))),
        ]);
    }

    #[Route('/api/stations/{slug}/usage-report/broadcasts.csv', name: 'api_usage_report_broadcasts_csv', methods: ['GET'])]
    public function broadcastsCsv(string $slug, Request $request): Response
    {
        $station = $this->access->view($slug);
        $range = $this->range($request);
        $rows = (function () use ($station, $range): \Generator {
            foreach ($this->report->broadcasts($station, $range) as ['broadcast' => $broadcast, 'fields' => $fields, 'missing' => $missing]) {
                $start = self::time($broadcast->start);
                yield [
                    $start->format('d.m.Y'), $start->format('H:i:s'),
                    ...($broadcast->running ? ['', ''] : [self::duration($broadcast->playedSeconds), (string) $broadcast->playedSeconds]),
                    ...self::recording($fields), $broadcast->title->rawTitle, RecordingFields::describe($missing),
                ];
            }
        })();

        return Csv::response(
            ['Datum', 'Uhrzeit', 'Dauer', 'Dauer in Sekunden', ...self::RECORDING_COLUMNS, 'Titel wie gesendet', 'Fehlende Angaben'],
            $rows, self::filename($station, $range, 'ausstrahlungen'),
        );
    }

    #[Route('/api/stations/{slug}/usage-report/titles.csv', name: 'api_usage_report_titles_csv', methods: ['GET'])]
    public function titlesCsv(string $slug, Request $request): Response
    {
        $station = $this->access->view($slug);
        $range = $this->range($request);

        return Csv::response(
            [...self::RECORDING_COLUMNS, 'Ausstrahlungen', 'Spieldauer', 'Spieldauer in Sekunden', 'Erste Ausstrahlung', 'Letzte Ausstrahlung', 'Titel wie gesendet', 'Fehlende Angaben'],
            array_map(static fn (array $row): array => [
                ...self::recording($row['fields']), (string) $row['title']->broadcasts,
                self::duration($row['title']->playedSeconds), (string) $row['title']->playedSeconds,
                self::time($row['title']->firstAt)->format('d.m.Y H:i:s'), self::time($row['title']->lastAt)->format('d.m.Y H:i:s'),
                $row['title']->rawTitle, RecordingFields::describe($row['missing']),
            ], $this->report->titles($station, $range)),
            self::filename($station, $range, 'titel'),
        );
    }

    #[Route('/api/stations/{slug}/usage-report/gaps.csv', name: 'api_usage_report_gaps_csv', methods: ['GET'])]
    public function gapsCsv(string $slug, Request $request): Response
    {
        $station = $this->access->view($slug);
        $range = $this->range($request);

        return Csv::response(
            ['Beginn', 'Ende', 'Dauer', 'Dauer in Sekunden', 'Grund', 'Titel'],
            array_map(static fn (array $gap): array => [
                self::time($gap['from'])->format('d.m.Y H:i:s'), self::time($gap['to'])->format('d.m.Y H:i:s'),
                self::duration($gap['to'] - $gap['from']), (string) ($gap['to'] - $gap['from']),
                implode(', ', array_map(static fn (string $reason): string => UsageReport::GAP_REASONS[$reason] ?? $reason, $gap['reasons'])), $gap['title'] ?? '',
            ], $this->report->gaps($station, $range)),
            self::filename($station, $range, 'luecken'),
        );
    }

    /** Angaben zu einem Titel nachtragen. Sie gelten für alle seine Ausstrahlungen; ohne Angaben fällt der Nachtrag weg. */
    #[Route('/api/stations/{slug}/track-details', name: 'api_track_details_save', methods: ['PUT'])]
    public function save(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $input = JsonInput::of($request);
        $rawTitle = $input->requiredString('raw_title', 'Titel wie gesendet', 1010);
        $fields = [
            'artist' => $input->string('artist', 'Interpret', false, 500),
            'title' => $input->string('title', 'Titel', false, 500),
            'album' => $input->string('album', 'Album', false, 500),
            'label' => $input->string('label', 'Label', false, 200),
            'label_code' => self::code($input->string('label_code', 'Labelcode', false, 20), 'label_code', RecordingFields::labelCode(...),
                'Der Labelcode „%s“ passt nicht. Er besteht aus „LC“ und vier bis sechs Ziffern, zum Beispiel LC 01234.'),
            'isrc' => self::code($input->string('isrc', 'ISRC', false, 40), 'isrc', RecordingFields::isrc(...),
                'Der ISRC „%s“ passt nicht. Er hat zwölf Zeichen: zwei Buchstaben für das Land, drei Zeichen für den Inhaber und sieben Ziffern, zum Beispiel DE-A12-26-00001.'),
            'catalogue_number' => $input->string('catalogue_number', 'Katalognummer oder EAN', false, 60),
        ];
        $isMusic = $input->bool('is_music', 'Musiktitel', true);
        $key = TrackDetails::keyFor($rawTitle);
        $details = $this->em->getRepository(TrackDetails::class)->findOneBy(['station' => $station, 'trackKey' => $key]);
        if ($details === null && !$this->wasPlayed($station, $rawTitle)) {
            throw ApiException::notFound(\sprintf('Der Titel „%s“ lief bei diesem Sender noch nicht. Lade die Seite neu und wähle den Titel aus der Liste.', $rawTitle));
        }
        if ($isMusic && array_filter($fields) === []) {
            if ($details !== null) {
                $this->em->remove($details);
                $this->audit->record($user, 'track_details.removed', 'station', $station->slug(), ['raw_title' => $rawTitle]);
                $this->em->flush();
            }

            return new JsonResponse(['raw_title' => $rawTitle, 'saved' => false]);
        }
        $details ??= new TrackDetails($station, $rawTitle, $this->clock->now());
        $details->update($fields, $isMusic, $this->clock->now());
        $this->em->persist($details);
        $this->audit->record($user, 'track_details.saved', 'station', $station->slug(), array_filter($details->toArray(), static fn (mixed $v): bool => $v !== null));
        $this->em->flush();

        return new JsonResponse($details->toArray() + ['saved' => true]);
    }

    private const RECORDING_COLUMNS = ['Interpret', 'Titel', 'Album', 'Label', 'Labelcode', 'ISRC', 'Katalognummer oder EAN'];

    /**
     * @param array<string, string> $fields
     *
     * @return list<string>
     */
    private static function recording(array $fields): array
    {
        return array_map(static fn (string $field): string => $fields[$field] ?? '', TrackDetails::FIELDS);
    }

    /** @param \Closure(string): ?string $normalize */
    private static function code(?string $value, string $field, \Closure $normalize, string $message): ?string
    {
        if ($value === null) {
            return null;
        }
        $message = \sprintf($message, $value);

        return $normalize($value) ?? throw ApiException::invalid($message, [$field => $message]);
    }

    private function wasPlayed(Station $station, string $rawTitle): bool
    {
        return $this->db->fetchOne('SELECT 1 FROM track_plays WHERE station_id = ? AND raw_title = ? LIMIT 1', [$station->id()->toRfc4122(), $rawTitle]) !== false;
    }

    private function range(Request $request): DateRange
    {
        return DateRangeQuery::read($request, $this->clock->now(), $this->settings->int('usage_reports.max_days'), 'usage_reports.max_days');
    }

    /** @return array<string, string> */
    private static function head(Station $station, DateRange $range): array
    {
        return [
            'station' => $station->slug(),
            'from' => $range->from->format('Y-m-d'),
            'to' => $range->lastDay()->format('Y-m-d'),
            'timezone' => date_default_timezone_get(),
        ];
    }

    private static function time(int $timestamp): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@'.$timestamp))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private static function duration(int $seconds): string
    {
        return \sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    }

    private static function filename(Station $station, DateRange $range, string $part): string
    {
        return \sprintf('sendemeldung-%s-%s-%s-%s.csv', $station->slug(), $range->from->format('Y-m-d'), $range->lastDay()->format('Y-m-d'), $part);
    }
}
