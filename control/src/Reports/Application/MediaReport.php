<?php

declare(strict_types=1);

namespace App\Reports\Application;

use App\Reports\Domain\StationBranding;
use App\Settings\Application\SettingsRegistry;
use App\Stats\Domain\ReportVersion;

/**
 * Baut die Mediadaten eines Monats aus einer Fassung. Jede Kennzahl und jeder Abschnitt nennt seine Definition mit dem
 * Regelstand der Fassung, damit Werbekunden die Zahlen prüfen können.
 */
final readonly class MediaReport
{
    private const MONTHS = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

    public function __construct(private SettingsRegistry $settings)
    {
    }

    /** @return array<string, mixed> */
    public function build(ReportVersion $version, ?StationBranding $branding): array
    {
        $figures = $version->figures();
        $rules = $version->rules();
        $totals = self::map($figures['totals'] ?? []);
        $previous = self::map($figures['previous_month'] ?? []);
        $lastYear = self::map($figures['previous_year'] ?? []);
        $rows = self::map($figures['rows'] ?? []);
        $color = $branding?->brandColor() ?? $this->settings->string('reports.default_brand_color');
        $min = (int) ($rules['min_session_duration_seconds'] ?? 0);
        $gap = (int) ($rules['session_merge_gap_seconds'] ?? 0);
        [$year, $month] = array_map('intval', explode('-', $version->period()));
        $counted = \sprintf('Gezählt werden Sitzungen ab %d Sekunden Dauer; Verbindungen mit Pausen bis %d Sekunden gelten als eine Sitzung.', $min, $gap);

        $recordedFrom = $figures['recorded_from'] ?? null;
        $recorded = \is_string($recordedFrom) ? ' Die Erfassung begann am '.(new \DateTimeImmutable($recordedFrom))->format('d.m.Y').'; gerechnet wird ab dort.' : '';

        $figureList = [
            self::figure('sessions', 'Sitzungen', $totals, $previous, $lastYear, static fn (float $v): string => self::int($v),
                'Gezählte Sitzungen, die im Monat beginnen. '.$counted),
            self::figure('listening_hours', 'Hörstunden', $totals, $previous, $lastYear, static fn (float $v): string => self::decimal($v, 1),
                'Summe der Hördauer im Monat. Eine Sitzung über die Monatsgrenze zählt mit dem Anteil, der in den Monat fällt.'),
            self::figure('average_duration_seconds', 'Durchschnittliche Hördauer', $totals, $previous, $lastYear, static fn (float $v): string => self::duration($v),
                ($rules['average_duration_basis'] ?? null) === 'active_sessions'
                    ? 'Hörsekunden im Monat geteilt durch die Zahl der Sitzungen, die im Monat liefen.'
                    : 'Hörsekunden im Monat geteilt durch die Zahl der Sitzungen, die im Monat begannen.'),
            self::figure('average_concurrent', 'Gleichzeitige Hörer im Durchschnitt', $totals, $previous, $lastYear, static fn (float $v): string => self::concurrent($v),
                'Hörsekunden geteilt durch die Sekunden des Monats: so viele Hörer waren im Mittel zugleich dabei.'.$recorded),
            self::figure('peak_concurrent', 'Gleichzeitige Hörer in der Spitze', $totals, $previous, $lastYear, static fn (float $v): string => self::int($v),
                'Höchster Stand gleichzeitiger Hörer in einer Viertelstunde des Monats.'),
        ];
        $channelNames = [];
        foreach ($this->settings->list('distribution.channels') as $entry) {
            [$key, $name] = explode('=', $entry, 2) + [1 => ''];
            $channelNames[$key] = $name;
        }
        $listenerDefinition = 'Verschiedene Hörer mit gezählter Sitzung im Zeitraum, im Durchschnitt über die Zeiträume mit Hörern. Ein Hörer ist die Verbindung aus Adresse und Player, unumkehrbar verschlüsselt mit einem Schlüssel, der nach dem Monatsabschluss gelöscht wird; über Monatsgrenzen hinweg lassen sich Hörer deshalb absichtlich nicht wiedererkennen.';
        $listenerKinds = [
            'day' => ['Einzelne Hörer je Tag', $listenerDefinition],
            'week' => ['Einzelne Hörer je Woche', 'Wie je Tag, gezählt je Kalenderwoche (Montag bis Sonntag) und gemittelt über die Wochen mit Hörern.'],
            'month' => ['Einzelne Hörer im Monat', 'Wie je Tag, gezählt über den ganzen Monat: jeder Hörer zählt einmal, egal wie oft er einschaltet.'],
        ];
        foreach ($listenerKinds as $kind => [$label, $definition]) {
            $figureList[] = self::figure($kind, $label, self::map($totals['listeners'] ?? []), self::map($previous['listeners'] ?? []), self::map($lastYear['listeners'] ?? []), static fn (float $v): string => self::int($v), $definition);
        }

        $top = $this->settings->int('reports.top_rows');
        $sections = [
            $this->daily(self::list($rows['day'] ?? []), $color, $recorded),
            $this->weekdays(self::list($rows['weekday'] ?? []), $color, $recorded),
            $this->breakdown('region', 'Regionen', self::list($rows['region'] ?? []), $top, $color, static fn (array $r): string => self::place($r, ['region', 'country']),
                'Bundesland oder Region nach der Adresse des Hörers (Datenbank DB-IP Lite). Die Adresse selbst wird danach verworfen.'),
            $this->breakdown('city', 'Städte', self::list($rows['city'] ?? []), $top, $color, static fn (array $r): string => self::place($r, ['city', 'region']),
                'Stadt nach der Adresse des Hörers (DB-IP Lite); bei Mobilfunk oft der Ort des Netzknotens.'),
            $this->breakdown('channel', 'Verbreitungswege', self::list($rows['channel'] ?? []), $top, $color, static fn (array $r): string => $channelNames[(string) ($r['channel'] ?? '')] ?? self::label($r['channel'] ?? ''),
                'Woher der Abruf kam: Parameter src im Link, sonst erkannt an Referer und Player nach '.\count(self::list($rules['platform_patterns'] ?? [])).' Mustern, sonst „'.($channelNames[(string) ($rules['default_channel'] ?? '')] ?? (string) ($rules['default_channel'] ?? '')).'“.'),
            $this->breakdown('stream', 'Streams und Formate', self::list($rows['stream'] ?? []), $top, $color, static fn (array $r): string => self::label($r['stream'] ?? ''),
                'Der Stream, mit dem eine Sitzung begann.'),
            $this->breakdown('player', 'Player', self::list($rows['player'] ?? []), $top, $color, static fn (array $r): string => self::label($r['player'] ?? ''),
                'Erkannt am User-Agent der Verbindung.'),
            $this->breakdown('device', 'Geräte', self::list($rows['device'] ?? []), $top, $color, static fn (array $r): string => self::label($r['device'] ?? ''),
                'Geräteart nach dem User-Agent der Verbindung.'),
            $this->shows(self::list($rows['show'] ?? [])),
        ];
        // Zuschauer von Video stehen nur in Monaten da, in denen der Sender Bild gesendet hat.
        if (\is_array($figures['video'] ?? null)) {
            $sections[] = $this->video(self::map($figures['video']), $min, $gap);
        }

        $bits = $rules['ipv6_prefix_bits'] ?? null;
        $listener = 'Unterschieden nach Internetanschluss und Player. '.(\is_int($bits)
            ? \sprintf('Bei IPv6 zählt das Netz des Anschlusses (die ersten %d Bit der Adresse), weil Geräte den Rest regelmäßig wechseln.', $bits)
            : 'Bei IPv6 zählt die ganze Adresse; wechselt ein Gerät sie, zählt derselbe Hörer erneut.');

        $excluded = \sprintf(
            'Nicht gezählt: Bots nach %d Mustern%s, Rechenzentren nach %d Netzbetreibern (ASN) und %d eigene Prüfnetze.',
            \count(self::list($rules['bot_patterns'] ?? [])),
            ($rules['exclude_missing_user_agent'] ?? false) === true ? ' und Abrufe ohne User-Agent' : '',
            \count(self::list($rules['excluded_asns'] ?? [])),
            (int) ($rules['excluded_networks_count'] ?? 0),
        );

        return [
            'station' => ['name' => $version->station()->name(), 'slug' => $version->station()->slug()],
            'period' => $version->period(),
            'period_label' => (self::MONTHS[$month] ?? (string) $month).' '.$year,
            'version' => $version->version(),
            'version_created_at' => $version->createdAt()->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d.m.Y'),
            'current' => !$version->isSuperseded(),
            'brand' => ['color' => $color, 'text' => self::textOn($color), 'logo' => $branding?->logo() !== null],
            'figures' => $figureList,
            'sections' => $sections,
            'rules' => [
                ['label' => 'Mindestdauer einer Sitzung', 'value' => $min.' Sekunden'],
                ['label' => 'Lücke innerhalb einer Sitzung', 'value' => $gap.' Sekunden'],
                ['label' => 'Einzelne Hörer', 'value' => $listener],
                ['label' => 'Ausschlüsse', 'value' => $excluded],
                ['label' => 'Zeitzone', 'value' => (string) ($figures['timezone'] ?? date_default_timezone_get())],
            ],
            'definition' => $counted.' '.$excluded.' Vergleiche: Vormonat und derselbe Monat im Vorjahr.',
            'attribution' => 'IP Geolocation by DB-IP (db-ip.com), CC BY 4.0',
        ];
    }

    /**
     * @param array<string, mixed> $now
     * @param array<string, mixed> $previous
     * @param array<string, mixed> $lastYear
     * @param callable(float): string $format
     *
     * @return array<string, mixed>
     */
    private static function figure(string $key, string $label, array $now, array $previous, array $lastYear, callable $format, string $definition): array
    {
        $value = $now[$key] ?? null;

        return [
            'key' => $key,
            'label' => $label,
            'value' => $value === null ? '–' : $format((float) $value),
            'raw' => $value,
            'previous_month' => self::change($value, $previous[$key] ?? null),
            'previous_year' => self::change($value, $lastYear[$key] ?? null),
            'definition' => $definition,
        ];
    }

    private static function change(mixed $now, mixed $before): ?string
    {
        if (!is_numeric($now) || !is_numeric($before) || (float) $before <= 0) {
            return null;
        }
        $percent = ((float) $now - (float) $before) / (float) $before * 100;

        return ($percent >= 0 ? '+' : '−').number_format(abs($percent), 1, ',', '.').' %';
    }

    /**
     * @param list<array<string, mixed>> $days
     *
     * @return array<string, mixed>
     */
    private function daily(array $days, string $color, string $recorded): array
    {
        $rows = array_map(static fn (array $d): array => [
            (new \DateTimeImmutable((string) $d['period']))->format('d.m.'),
            // Tage ohne Erfassung sind leer; eine 0 heißt: Niemand hat gehört.
            ...($d['average_concurrent'] === null ? ['–', '–', '–'] : [
                self::decimal((int) $d['listening_seconds'] / 3600, 1),
                self::concurrent((float) $d['average_concurrent']),
                self::int((float) ($d['peak_concurrent'] ?? 0)),
            ]),
        ], $days);
        $definition = 'Je Tag in Ortszeit: Hörstunden, gleichzeitige Hörer im Durchschnitt (Hörsekunden geteilt durch die Sekunden des Tages) und in der Spitze (höchste Viertelstunde).'.$recorded;

        return [
            'key' => 'day', 'title' => 'Verlauf im Monat', 'definition' => $definition,
            'columns' => ['Tag', 'Hörstunden', 'Gleichzeitig im Schnitt', 'Spitze'], 'rows' => $rows,
            'chart' => SvgChart::line(
                array_map(static fn (array $d): ?float => $d['average_concurrent'] === null ? null : (float) $d['average_concurrent'], $days),
                array_map(static fn (array $d): string => (new \DateTimeImmutable((string) $d['period']))->format('d.m.'), $days),
                $color, 'Gleichzeitige Hörer im Durchschnitt je Tag', $definition,
            ),
        ];
    }

    /**
     * @param list<array<string, mixed>> $cells
     *
     * @return array<string, mixed>
     */
    private function weekdays(array $cells, string $color, string $recorded): array
    {
        $values = [];
        $best = [];
        foreach ($cells as $cell) {
            if ($cell['average_concurrent'] === null) {
                continue;
            }
            $value = (float) $cell['average_concurrent'];
            $values[(int) $cell['weekday']][(int) $cell['hour']] = $value;
            $best[] = ['weekday' => (int) $cell['weekday'], 'hour' => (int) $cell['hour'], 'value' => $value];
        }
        usort($best, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);
        $days = [1 => 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
        $rows = array_map(static fn (array $b): array => [
            $days[$b['weekday']].', '.\sprintf('%02d–%02d Uhr', $b['hour'], ($b['hour'] + 1) % 24),
            self::concurrent($b['value']),
        ], \array_slice(array_values(array_filter($best, static fn (array $b): bool => $b['value'] > 0)), 0, 5));
        $definition = 'Gleichzeitige Hörer im Durchschnitt je Wochentag und Stunde in Ortszeit, gemittelt über die Tage des Monats. Je dunkler, desto mehr Hörer.'.$recorded;

        return [
            'key' => 'weekday', 'title' => 'Wochenraster', 'definition' => $definition,
            'columns' => ['Stärkste Stunden', 'Gleichzeitig im Schnitt'], 'rows' => $rows,
            'chart' => SvgChart::grid($values, $color, 'Gleichzeitige Hörer je Wochentag und Stunde', $definition),
        ];
    }

    /**
     * @param list<array<string, mixed>>                 $list
     * @param callable(array<string, mixed>): string    $label
     *
     * @return array<string, mixed>
     */
    private function breakdown(string $key, string $title, array $list, int $top, string $color, callable $label, string $definition): array
    {
        $shown = \array_slice($list, 0, $top);
        $rest = \array_slice($list, $top);
        $rows = array_map(static fn (array $r): array => [
            $label($r),
            self::decimal((int) $r['listening_seconds'] / 3600, 1),
            self::int((float) $r['sessions']),
            $r['share_percent'] === null ? '–' : self::decimal((float) $r['share_percent'], 1).' %',
        ], $shown);
        if ($rest !== []) {
            $restSeconds = array_sum(array_map(static fn (array $r): int => (int) $r['listening_seconds'], $rest));
            $restShare = array_sum(array_map(static fn (array $r): float => (float) ($r['share_percent'] ?? 0), $rest));
            $rows[] = [\sprintf('Weitere (%d)', \count($rest)), self::decimal($restSeconds / 3600, 1), self::int(array_sum(array_map(static fn (array $r): int => (int) $r['sessions'], $rest))), self::decimal($restShare, 1).' %'];
        }
        $fullDefinition = $definition.' Anteil an den Hörstunden des Monats.';

        return [
            'key' => $key, 'title' => $title, 'definition' => $fullDefinition,
            'columns' => [$title, 'Hörstunden', 'Sitzungen', 'Anteil'], 'rows' => $rows,
            'chart' => $shown === [] ? null : SvgChart::bars(array_map(static fn (array $r): array => [
                'label' => $label($r),
                'value' => (float) ($r['share_percent'] ?? 0),
                'display' => self::decimal((float) ($r['share_percent'] ?? 0), 1).' %',
            ], $shown), $color, $title.': Anteil an den Hörstunden', $fullDefinition),
        ];
    }

    /**
     * @param list<array<string, mixed>> $shows
     *
     * @return array<string, mixed>
     */
    private function shows(array $shows): array
    {
        return [
            'key' => 'show', 'title' => 'Sendungen',
            'definition' => 'Termine aus dem Sendeplan. Hörstunden und gleichzeitige Hörer während der Termine; Hörer je Termin sind verschiedene Hörer mit gezählter Sitzung im Termin, gemittelt über die Termine.',
            'columns' => ['Sendung', 'Termine', 'Hörstunden', 'Gleichzeitig im Schnitt', 'Hörer je Termin'],
            'rows' => array_map(static fn (array $s): array => [
                (string) $s['show'],
                self::int((float) $s['occurrences']),
                ...($s['average_concurrent'] === null ? ['–', '–', '–'] : [
                    self::decimal((int) $s['listening_seconds'] / 3600, 1),
                    self::concurrent((float) $s['average_concurrent']),
                    self::decimal((float) $s['average_listeners'], 1),
                ]),
            ], $shows),
            'chart' => null,
        ];
    }

    /**
     * Zuschauer von Video als eigener Abschnitt neben den Zahlen des Hörfunks.
     *
     * @param array<string, mixed> $video
     *
     * @return array<string, mixed>
     */
    private function video(array $video, int $min, int $gap): array
    {
        $totals = self::map($video['totals'] ?? []);
        $rows = [
            ['Zuschauer', self::int((float) ($totals['viewers'] ?? 0))],
            ['Sitzungen', self::int((float) ($totals['sessions'] ?? 0))],
            ['Sehstunden', self::decimal((float) ($totals['watch_seconds'] ?? 0) / 3600, 1)],
            ['Durchschnittliche Sehdauer', self::duration((float) ($totals['average_duration_seconds'] ?? 0))],
            ['Gleichzeitige Zuschauer in der Spitze', self::int((float) ($totals['peak_concurrent'] ?? 0))],
        ];
        foreach (self::list($video['qualities'] ?? []) as $quality) {
            if (\is_array($quality)) {
                $rows[] = ['Anteil der Qualität '.self::label($quality['quality'] ?? ''), self::decimal((float) ($quality['share_percent'] ?? 0), 1).' %'];
            }
        }

        return [
            'key' => 'video', 'title' => 'Video',
            'definition' => \sprintf('Zuschauer des Live-Bildes im Monat. Sie stehen neben der Hörerstatistik und gehen in keine Zahl des Hörfunks ein. Gezählt werden Sitzungen ab %d Sekunden Dauer; Abrufe mit Pausen bis %d Sekunden gelten als eine Sitzung. Der Anteil einer Qualität ist ihr Anteil an den abgerufenen Segmenten.', $min, $gap),
            'columns' => ['Zuschauer von Video', 'Wert'],
            'rows' => $rows,
            'chart' => null,
        ];
    }

    /** Schwarz oder Weiß auf der Senderfarbe, je nachdem, was mehr Kontrast hat. */
    public static function textOn(string $color): string
    {
        $channels = array_map(static function (string $hex): float {
            $c = hexdec($hex) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));
        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        // Tinte #111111 hat die relative Leuchtdichte 0,0056.
        return ($luminance + 0.05) / 0.0556 >= 1.05 / ($luminance + 0.05) ? '#111111' : '#ffffff';
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $keys
     */
    private static function place(array $row, array $keys): string
    {
        $parts = array_values(array_filter(array_map(static fn (string $k): string => (string) ($row[$k] ?? ''), $keys), static fn (string $p): bool => $p !== ''));

        return $parts === [] ? 'unbekannt' : implode(', ', $parts);
    }

    private static function label(mixed $value): string
    {
        return $value === null || $value === '' ? 'unbekannt' : (string) $value;
    }

    private static function int(float $value): string
    {
        return number_format($value, 0, ',', '.');
    }

    private static function decimal(float $value, int $places): string
    {
        return number_format($value, $places, ',', '.');
    }

    /** Gleichzeitige Hörer: unter 10 mit zwei Stellen, damit kleine Sender keine Reihe von „0,0“ sehen. */
    private static function concurrent(float $value): string
    {
        return self::decimal($value, $value < 10 ? 2 : 1);
    }

    private static function duration(float $seconds): string
    {
        $minutes = intdiv((int) $seconds, 60);

        return $minutes >= 60 ? \sprintf('%d Std. %02d Min.', intdiv($minutes, 60), $minutes % 60) : \sprintf('%d Min. %02d Sek.', $minutes, (int) $seconds % 60);
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        return \is_array($value) ? array_values($value) : [];
    }
}
