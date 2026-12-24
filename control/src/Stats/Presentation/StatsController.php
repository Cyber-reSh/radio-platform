<?php

declare(strict_types=1);

namespace App\Stats\Presentation;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use App\Stats\Application\KpiQuery;
use App\Stats\Application\ListeningHabits;
use App\Stats\Application\StatsFilter;
use App\Stats\Application\TrackStats;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Kennzahlen eines Senders als JSON und CSV. Zeitraum in Ortszeit, `to` einschließlich.
 * Ohne Angabe gilt der laufende Monat bis heute.
 */
final readonly class StatsController
{
    private const WEEKDAYS = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag'];
    private const CSV_COLUMNS = [
        'period' => 'Zeitraum', 'weekday' => 'Wochentag', 'hour' => 'Stunde', 'country' => 'Land', 'region' => 'Region',
        'city' => 'Stadt', 'channel' => 'Verbreitungsweg', 'stream' => 'Stream', 'player' => 'Player', 'device' => 'Gerät',
        'sessions' => 'Sitzungen', 'listening_seconds' => 'Hörstunden', 'average_duration_seconds' => 'Durchschnittliche Hördauer (Minuten)',
        'average_concurrent' => 'Gleichzeitige Hörer im Durchschnitt', 'peak_concurrent' => 'Gleichzeitige Hörer in der Spitze',
        'share_percent' => 'Anteil an den Hörstunden (%)', 'show' => 'Sendung', 'occurrences' => 'Termine',
        'average_listeners' => 'Hörer je Termin im Durchschnitt', 'played_at' => 'Beginn', 'artist' => 'Interpret',
        'title' => 'Titel', 'raw_title' => 'Titel wie gesendet', 'listeners' => 'Hörer',
        'duration' => 'Hördauer', 'sessions_percent' => 'Anteil an den Sitzungen (%)', 'typical_duration_seconds' => 'Typische Hördauer (Minuten)',
        'strongest_hour' => 'Stärkste Stunde',
    ];
    private const HABIT_TABLES = ['hours', 'durations', 'media', 'media_hours'];

    public function __construct(
        private StationAccess $access,
        private KpiQuery $kpis,
        private TrackStats $tracks,
        private ListeningHabits $habits,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    /** Mit `totals=0` kommen nur die Zeilen der Gruppierung; die Kennzahlen samt Vergleichen rechnet eine Anfrage je Ansicht. */
    #[Route('/api/stations/{slug}/stats', name: 'api_stats_show', methods: ['GET'])]
    public function show(string $slug, Request $request): JsonResponse
    {
        $station = $this->access->view($slug);
        [$filter, $group] = $this->filter($station, $request);

        return new JsonResponse([
            'station' => $station->slug(),
            'from' => $filter->from->format('Y-m-d'),
            'to' => $filter->to->modify('-1 day')->format('Y-m-d'),
            'timezone' => date_default_timezone_get(),
            'filters' => ['stream' => $request->query->getString('stream') ?: null, 'channel' => $filter->channel],
            'group' => $group,
            'definitions' => [
                'min_session_duration_seconds' => $this->settings->int('stats.min_session_duration'),
                'session_merge_gap_seconds' => $this->settings->int('stats.session_merge_gap'),
            ],
        ] + (self::choice($request, 'totals', ['1', '0'], 'Die Angabe zu den Kennzahlen') === '1' ? $this->totals($filter) : []) + [
            'rows' => $this->kpis->rows($filter, $group),
        ]);
    }

    /** @return array<string, mixed> Kennzahlen des Zeitraums und seine Vergleiche */
    private function totals(StatsFilter $filter): array
    {
        // Ein laufender Zeitraum wird bis zur letzten vollen Stunde verglichen, der frühere bis zur selben Uhrzeit und
        // ohne Sitzungen, die damals um diese Zeit noch liefen: Die von heute fehlen noch.
        $now = $this->clock->now()->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $until = $filter->to > $now ? $now->setTime((int) $now->format('G'), 0) : null;
        $comparable = $until === null || $until > $filter->from;

        return [
            'totals' => $this->kpis->totals($filter),
            // Vergleiche nur, wenn die Erfassung den Vergleichszeitraum abdeckt; sonst null („kein Vergleich“).
            'compared_until' => $comparable ? $until?->format(\DATE_ATOM) : null,
            'compared' => $comparable && $until !== null ? $this->kpis->totals($filter->until($until)) : null,
            'previous' => $comparable ? $this->covered($filter->previous($until, $now)) : null,
            'previous_year' => $comparable ? $this->covered($filter->previousYear($until, $now)) : null,
            'recorded_since' => $this->kpis->recordedSince($filter->stationId)?->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d'),
        ];
    }

    #[Route('/api/stations/{slug}/stats.csv', name: 'api_stats_csv', methods: ['GET'])]
    public function csv(string $slug, Request $request): Response
    {
        $station = $this->access->view($slug);
        [$filter, $group] = $this->filter($station, $request);

        return $this->csvResponse($this->kpis->rows($filter, $group), $station, $filter, $group);
    }

    #[Route('/api/stations/{slug}/stats/tracks', name: 'api_stats_tracks', methods: ['GET'])]
    public function tracks(string $slug, Request $request): JsonResponse
    {
        $station = $this->access->view($slug);
        [$filter] = $this->filter($station, $request);

        return new JsonResponse([
            'station' => $station->slug(),
            'from' => $filter->from->format('Y-m-d'),
            'to' => $filter->to->modify('-1 day')->format('Y-m-d'),
            'limit' => $this->settings->int('stats.track_rows_max'),
            'rows' => $this->tracks->rows($filter),
        ]);
    }

    #[Route('/api/stations/{slug}/stats/tracks.csv', name: 'api_stats_tracks_csv', methods: ['GET'])]
    public function tracksCsv(string $slug, Request $request): Response
    {
        $station = $this->access->view($slug);
        [$filter] = $this->filter($station, $request);

        return $this->csvResponse($this->tracks->rows($filter), $station, $filter, 'titel');
    }

    /** Wann, wie lange und worüber gehört wird (days: all, workdays, weekend; by: device, player, channel, stream). */
    #[Route('/api/stations/{slug}/stats/habits', name: 'api_stats_habits', methods: ['GET'])]
    public function habits(string $slug, Request $request): JsonResponse
    {
        $station = $this->access->view($slug);
        [$filter] = $this->filter($station, $request);
        $days = self::choice($request, 'days', array_keys(ListeningHabits::DAYS), 'Die Auswahl der Tage');
        $by = self::choice($request, 'by', array_keys(ListeningHabits::MEDIA), 'Die Aufteilung');

        return new JsonResponse([
            'station' => $station->slug(),
            'from' => $filter->from->format('Y-m-d'),
            'to' => $filter->to->modify('-1 day')->format('Y-m-d'),
            'days' => $days,
            'by' => $by,
        ] + $this->habits->measure($filter, $days, $by));
    }

    #[Route('/api/stations/{slug}/stats/habits.csv', name: 'api_stats_habits_csv', methods: ['GET'])]
    public function habitsCsv(string $slug, Request $request): Response
    {
        $station = $this->access->view($slug);
        [$filter] = $this->filter($station, $request);
        $days = self::choice($request, 'days', array_keys(ListeningHabits::DAYS), 'Die Auswahl der Tage');
        $by = self::choice($request, 'by', array_keys(ListeningHabits::MEDIA), 'Die Aufteilung');
        $table = self::choice($request, 'table', self::HABIT_TABLES, 'Die Tabelle');
        $habits = $this->habits->measure($filter, $days, $by);
        $rows = match ($table) {
            'hours' => $habits['hours'],
            'durations' => $habits['durations'],
            default => [],
        };
        foreach ($table === 'media' || $table === 'media_hours' ? $habits['media'] : [] as $medium) {
            $name = [$by => $medium['medium'] ?? \sprintf('Weitere (%d)', $medium['others'])];
            if ($table === 'media') {
                $rows[] = $name + [
                    'sessions' => $medium['sessions'],
                    'listening_seconds' => $medium['listening_seconds'],
                    'share_percent' => $medium['share_percent'],
                    'typical_duration_seconds' => $medium['typical_duration_seconds'],
                    'strongest_hour' => $medium['strongest_hour'],
                ];
                continue;
            }
            foreach ($medium['hours'] as $hour => $seconds) {
                $rows[] = $name + ['hour' => $hour, 'listening_seconds' => $seconds];
            }
        }

        return $this->csvResponse($rows, $station, $filter, implode('-', ['hoergewohnheiten', $table, ...(str_starts_with($table, 'media') ? [$by] : []), ...($days === 'all' ? [] : [$days])]));
    }

    /**
     * Auswahl aus einer festen Liste; ohne Angabe gilt der erste Wert.
     *
     * @template T of string
     *
     * @param non-empty-list<T> $allowed
     *
     * @return T
     */
    private static function choice(Request $request, string $parameter, array $allowed, string $what): string
    {
        $value = $request->query->getString($parameter, $allowed[0]);
        foreach ($allowed as $candidate) {
            if ($candidate === $value) {
                return $candidate;
            }
        }

        throw ApiException::invalid(\sprintf('%s „%s“ gibt es nicht. Möglich sind: %s.', $what, $value, implode(', ', $allowed)), [$parameter => 'Unbekannter Wert.']);
    }

    /** @return array<string, mixed>|null */
    private function covered(StatsFilter $period): ?array
    {
        return $this->kpis->covers($period) ? $this->kpis->totals($period) : null;
    }

    /** @param list<array<string, string|int|float|null>> $rows */
    private function csvResponse(array $rows, Station $station, StatsFilter $filter, string $suffix): Response
    {
        $columns = [];
        foreach ($rows[0] ?? [] as $column => $value) {
            if (isset(self::CSV_COLUMNS[$column])) {
                $columns[] = $column;
            }
        }
        if ($columns === []) {
            $columns = ['sessions', 'listening_seconds'];
        }
        $lines = [implode(';', array_map(static fn (string $c): string => self::cell(self::CSV_COLUMNS[$c]), $columns))];
        foreach ($rows as $row) {
            $lines[] = implode(';', array_map(static fn (string $c): string => self::cell(self::csvValue($c, $row[$c] ?? null)), $columns));
        }
        $name = \sprintf('statistik-%s-%s-%s-%s.csv', $station->slug(), $filter->from->format('Y-m-d'), $filter->to->modify('-1 day')->format('Y-m-d'), $suffix);

        return new Response("\u{FEFF}".implode("\r\n", $lines)."\r\n", 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @return array{StatsFilter, string} */
    private function filter(Station $station, Request $request): array
    {
        $zone = new \DateTimeZone(date_default_timezone_get());
        $today = $this->clock->now()->setTimezone($zone)->setTime(0, 0);
        $from = self::date($request->query->getString('from'), 'from') ?? $today->modify('first day of this month');
        $to = self::date($request->query->getString('to'), 'to') ?? $today;
        if ($to < $from) {
            throw ApiException::invalid('Das Ende des Zeitraums liegt vor seinem Beginn. Tausch „von“ und „bis“.', ['to' => 'Muss am oder nach dem Beginn liegen.']);
        }
        $days = (int) $from->diff($to)->days + 1;
        $max = $this->settings->int('stats.max_query_days');
        if ($days > $max) {
            throw ApiException::invalid(\sprintf('Der Zeitraum umfasst %d Tage, erlaubt sind höchstens %d (Einstellung „stats.max_query_days“). Wähle einen kürzeren Zeitraum.', $days, $max), ['from' => 'Zeitraum zu lang.']);
        }

        $group = $request->query->getString('group', 'day');
        if (!\in_array($group, KpiQuery::GROUPS, true)) {
            throw ApiException::invalid(\sprintf('Die Gruppierung „%s“ gibt es nicht. Möglich sind: %s.', $group, implode(', ', KpiQuery::GROUPS)), ['group' => 'Unbekannte Gruppierung.']);
        }

        $streamId = null;
        $streamSlug = $request->query->getString('stream');
        if ($streamSlug !== '') {
            foreach ($station->streams() as $stream) {
                if ($stream->template()->slug() === $streamSlug) {
                    $streamId = $stream->id()->toRfc4122();
                }
            }
            if ($streamId === null) {
                throw ApiException::invalid(\sprintf('Den Stream „%s“ gibt es bei diesem Sender nicht. Lass den Filter weg oder wähle einen Stream aus der Liste.', $streamSlug), ['stream' => 'Unbekannter Stream.']);
            }
        }
        $channel = $request->query->getString('channel');
        if ($channel !== '' && preg_match('~^[a-z0-9][a-z0-9_-]{0,39}$~', $channel) !== 1) {
            throw ApiException::invalid('Der Verbreitungsweg enthält unerlaubte Zeichen. Erlaubt sind Kleinbuchstaben, Ziffern, - und _.', ['channel' => 'Ungültiger Verbreitungsweg.']);
        }

        return [new StatsFilter($station->id()->toRfc4122(), $from, $to->modify('+1 day'), $streamId, $channel === '' ? null : $channel), $group];
    }

    private static function date(string $value, string $field): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone(date_default_timezone_get()));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw ApiException::invalid(\sprintf('„%s“ ist kein gültiges Datum. Gib das Datum als JJJJ-MM-TT an, etwa 2026-12-01.', $value), [$field => 'Datum als JJJJ-MM-TT.']);
        }

        return $date;
    }

    private static function csvValue(string $column, string|int|float|null $value): string
    {
        if ($value === null) {
            return '';
        }

        return match ($column) {
            'listening_seconds' => number_format((int) $value / 3600, 2, ',', ''),
            'average_duration_seconds', 'typical_duration_seconds' => number_format((int) $value / 60, 1, ',', ''),
            'average_concurrent' => number_format((float) $value, 2, ',', ''),
            'share_percent', 'sessions_percent' => number_format((float) $value, 1, ',', ''),
            'weekday' => self::WEEKDAYS[(int) $value] ?? (string) $value,
            'played_at' => (new \DateTimeImmutable((string) $value))->format('d.m.Y H:i:s'),
            'average_listeners' => number_format((float) $value, 1, ',', ''),
            'hour', 'strongest_hour' => \sprintf('%02d:00', (int) $value),
            'country', 'region', 'city', 'channel', 'stream', 'player', 'device', 'artist', 'title' => $value === '' ? 'unbekannt' : (string) $value,
            default => (string) $value,
        };
    }

    /** Ein Feld für Tabellenprogramme: in Anführungszeichen, wenn nötig; Formelzeichen am Anfang werden entschärft. */
    private static function cell(string $value): string
    {
        if ($value !== '' && str_contains('=+-@', $value[0]) && !is_numeric(str_replace(',', '.', $value))) {
            $value = "'".$value;
        }
        if (strpbrk($value, ";\"\r\n") !== false) {
            return '"'.str_replace('"', '""', $value).'"';
        }

        return $value;
    }
}
