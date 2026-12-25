<?php

declare(strict_types=1);

namespace App\UsageReports\Application;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\DateRange;
use App\Stations\Domain\Station;
use App\Stats\Application\KpiQuery;
use App\Stats\Application\StatsFilter;
use Psr\Clock\ClockInterface;

/**
 * Sendemeldung eines Senders für GEMA und GVL: Ausstrahlungen und Titel mit den Angaben zum Tonträger, Lücken mit
 * Grund und die Kennzahlen, nach denen sich die Vergütung richtet.
 */
final readonly class UsageReport
{
    /** Gründe einer Lücke; die drei ersten folgen aus der Sendezeit (Airtime), der letzte aus der Länge eines Titels. */
    public const GAP_REASONS = [
        Airtime::OFF_AIR => 'Keine Zuspielung oder nur Stille',
        Airtime::ON_AIR => 'Auf Sendung ohne Titelangabe',
        Airtime::UNKNOWN => 'Grund nicht mehr feststellbar',
        self::LONG_TITLE => 'Titel läuft auffällig lang',
    ];
    public const LONG_TITLE = 'long_title';

    public const SHOW_OPEN = 'open';
    public const SHOW_ALL = 'all';
    public const SHOW_SPOKEN = 'spoken';
    public const SHOWS = [self::SHOW_OPEN, self::SHOW_ALL, self::SHOW_SPOKEN];

    public function __construct(
        private BroadcastLog $log,
        private Airtime $airtime,
        private KpiQuery $kpis,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Ausstrahlungen mit Musik, die im Zeitraum beginnen.
     *
     * @return \Generator<int, array{broadcast: Broadcast, fields: array<string, string>, missing: list<string>}>
     */
    public function broadcasts(Station $station, DateRange $range): \Generator
    {
        $required = $this->settings->list('usage_reports.required_fields');
        foreach ($this->log->read($station, $range->from, $range->to) as $broadcast) {
            if ($broadcast->start < $range->from->getTimestamp() || !$broadcast->title->isMusic) {
                continue;
            }
            $fields = $broadcast->title->fields($broadcast->delivered);
            $missing = RecordingFields::missing($fields, $required);
            yield ['broadcast' => $broadcast, 'fields' => $fields, 'missing' => $broadcast->running ? [...$missing, 'duration'] : $missing];
        }
    }

    /**
     * Titel des Zeitraums, die meistgespielten zuerst.
     *
     * @return list<array{title: LoggedTitle, fields: array<string, string>, missing: list<string>}>
     */
    public function titles(Station $station, DateRange $range, string $show = self::SHOW_ALL, string $search = ''): array
    {
        $required = $this->settings->list('usage_reports.required_fields');
        $search = mb_strtolower(trim($search));
        $rows = [];
        foreach (self::counted($this->log->read($station, $range->from, $range->to), $range->from->getTimestamp()) as $title) {
            if ($title->isMusic === ($show === self::SHOW_SPOKEN)) {
                continue;
            }
            $fields = $title->fields();
            $missing = RecordingFields::missing($fields, $required);
            if ($show === self::SHOW_OPEN && $missing === []) {
                continue;
            }
            if ($search !== '' && !str_contains(mb_strtolower($title->rawTitle.' '.implode(' ', $fields)), $search)) {
                continue;
            }
            $rows[] = ['title' => $title, 'fields' => $fields, 'missing' => $missing];
        }
        usort($rows, static fn (array $a, array $b): int => [$b['title']->broadcasts, $a['title']->rawTitle] <=> [$a['title']->broadcasts, $b['title']->rawTitle]);

        return $rows;
    }

    /** @return list<array{from: int, to: int, reasons: list<string>, title: ?string}> der Zeit nach sortiert */
    public function gaps(Station $station, DateRange $range): array
    {
        return $this->findGaps($this->log->read($station, $range->from, $range->to), $this->airtime->segments($station, $range->from, $range->to), $range);
    }

    /** @return array<string, mixed> */
    public function summary(Station $station, DateRange $range): array
    {
        $log = $this->log->read($station, $range->from, $range->to);
        $segments = $this->airtime->segments($station, $range->from, $range->to);
        $from = $range->from->getTimestamp();
        $until = min($range->to->getTimestamp(), $this->clock->now()->getTimestamp());
        $musicSeconds = 0;
        foreach ($log as $broadcast) {
            if ($broadcast->title->isMusic) {
                // Anteil im Zeitraum: Der erste und der letzte Titel können über seine Grenzen laufen.
                $musicSeconds += min($broadcast->playedSeconds, max(0, min($broadcast->end, $until) - max($broadcast->start, $from)));
            }
        }
        $airtime = 0;
        $complete = true;
        foreach ($segments as $segment) {
            $airtime += $segment['state'] === Airtime::ON_AIR ? $segment['to'] - $segment['from'] : 0;
            $complete = $complete && $segment['state'] !== Airtime::UNKNOWN;
        }
        $titles = self::counted($log, $from);
        $music = array_filter($titles, static fn (LoggedTitle $title): bool => $title->isMusic);
        $required = $this->settings->list('usage_reports.required_fields');
        $gaps = $this->findGaps($log, $segments, $range);

        return [
            'broadcasts' => array_sum(array_map(static fn (LoggedTitle $title): int => $title->broadcasts, $music)),
            'titles' => \count($music),
            'open_titles' => \count(array_filter($music, static fn (LoggedTitle $title): bool => RecordingFields::missing($title->fields(), $required) !== [])),
            'spoken' => \count($titles) - \count($music),
            'music_seconds' => $musicSeconds,
            'airtime_seconds' => $airtime,
            'airtime_complete' => $complete,
            'music_percent' => $airtime > 0 && $complete ? min(100.0, round(100 * $musicSeconds / $airtime, 1)) : null,
        ] + $this->listeners($station, $range, $complete ? $airtime : 0) + [
            'gaps' => [
                'total' => \count($gaps),
                'rows' => \array_slice($gaps, 0, $this->settings->int('usage_reports.rows_max')),
            ],
        ];
    }

    /** @return array{home_country: string, average_home_listeners: ?float, foreign_percent: ?float, listeners_per_day: ?int} */
    private function listeners(Station $station, DateRange $range, int $airtime): array
    {
        $filter = new StatsFilter($station->id()->toRfc4122(), $range->from, $range->to);
        $home = $this->settings->string('usage_reports.home_country');
        $seconds = ['home' => 0, 'foreign' => 0];
        foreach ($this->kpis->rows($filter, 'region') as $row) {
            $country = (string) ($row['country'] ?? '');
            if ($country !== '') {
                $seconds[$country === $home ? 'home' : 'foreign'] += (int) $row['listening_seconds'];
            }
        }
        $known = array_sum($seconds);

        return [
            'home_country' => $home,
            'average_home_listeners' => $airtime > 0 ? round($seconds['home'] / $airtime, 2) : null,
            'foreign_percent' => $known > 0 ? round(100 * $seconds['foreign'] / $known, 1) : null,
            'listeners_per_day' => $this->kpis->totals($filter)['listeners']['day'],
        ];
    }

    /**
     * Zählt die Ausstrahlungen, die im Zeitraum beginnen, je Titel.
     *
     * @param list<Broadcast> $log
     *
     * @return list<LoggedTitle>
     */
    private static function counted(array $log, int $from): array
    {
        $titles = [];
        foreach ($log as $broadcast) {
            if ($broadcast->start >= $from) {
                $broadcast->title->count($broadcast);
                $titles[spl_object_id($broadcast->title)] = $broadcast->title;
            }
        }

        return array_values($titles);
    }

    /**
     * @param list<Broadcast>                                     $log
     * @param list<array{from: int, to: int, state: string}> $segments
     *
     * @return list<array{from: int, to: int, reasons: list<string>, title: ?string}>
     */
    private function findGaps(array $log, array $segments, DateRange $range): array
    {
        $shortest = $this->settings->int('usage_reports.gap_minutes') * 60;
        $longest = $this->settings->int('usage_reports.long_title_minutes') * 60;
        $end = min($range->to->getTimestamp(), $this->clock->now()->getTimestamp());
        $cursor = $range->from->getTimestamp();
        $gaps = [];
        $silent = static function (int $from, int $to) use (&$gaps, $segments, $shortest): void {
            if ($to - $from < $shortest) {
                return;
            }
            $reasons = [];
            foreach ($segments as $segment) {
                if ($segment['from'] < $to && $segment['to'] > $from) {
                    $reasons[$segment['state']] = true;
                }
            }
            $gaps[] = ['from' => $from, 'to' => $to, 'reasons' => array_map(strval(...), array_keys($reasons)), 'title' => null];
        };
        foreach ($log as $broadcast) {
            $silent($cursor, min($broadcast->start, $end));
            if ($broadcast->start >= $range->from->getTimestamp() && $broadcast->title->isMusic && $broadcast->playedSeconds > $longest) {
                $gaps[] = ['from' => $broadcast->start, 'to' => $broadcast->end, 'reasons' => [self::LONG_TITLE], 'title' => $broadcast->title->rawTitle];
            }
            $cursor = max($cursor, $broadcast->end);
        }
        $silent($cursor, $end);

        return $gaps;
    }
}
