<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use App\Video\Application\ViewerStats;
use Doctrine\DBAL\Connection;

/**
 * Stellt die Kennzahlen eines Monats und den Regelstand für eine Fassung zusammen.
 */
final readonly class ReportFigures
{
    /** Gruppierungen, die eine Fassung enthält. */
    public const GROUPS = ['day', 'weekday', 'region', 'city', 'channel', 'stream', 'player', 'device', 'show'];

    public function __construct(private KpiQuery $kpis, private SettingsRegistry $settings, private Connection $db, private ViewerStats $viewers)
    {
    }

    /** Erster Tag des Monats „JJJJ-MM“ in Ortszeit. */
    public static function monthStart(string $period): \DateTimeImmutable
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $period.'-01', new \DateTimeZone(date_default_timezone_get()));
        if ($start === false || $start->format('Y-m') !== $period) {
            throw new \InvalidArgumentException(\sprintf('Der Zeitraum „%s“ hat nicht die Form JJJJ-MM.', $period));
        }

        return $start;
    }

    /** @return array<string, mixed> */
    public function figures(string $stationId, string $period): array
    {
        $from = self::monthStart($period);
        $filter = new StatsFilter($stationId, $from, $from->modify('+1 month'));
        $rows = [];
        foreach (self::GROUPS as $group) {
            $rows[$group] = $this->kpis->rows($filter, $group);
        }

        $since = $this->kpis->recordedSince($stationId);
        $previousMonth = new StatsFilter($stationId, $from->modify('-1 month'), $from);
        // Zuschauer von Video stehen nur in Monaten da, in denen der Sender Bild gesendet hat, neben den Zahlen des Hörfunks.
        $video = $this->viewers->report($stationId, $from, $from->modify('+1 month'));

        return [
            'period' => $period,
            'from' => $from->format('Y-m-d'),
            'to' => $from->modify('last day of this month')->format('Y-m-d'),
            'timezone' => $from->getTimezone()->getName(),
            // Begann die Erfassung erst im Monat, rechnen die Durchschnitte ab dort; der Bericht nennt den Tag.
            'recorded_from' => $since !== null && $since > $from ? $since->setTimezone($from->getTimezone())->format('Y-m-d') : null,
            'totals' => $this->kpis->totals($filter),
            // Ohne vollständig erfassten Vergleichsmonat steht in den Mediadaten kein Vergleich (Issue 80).
            'previous_month' => $this->kpis->covers($previousMonth) ? $this->kpis->totals($previousMonth) : null,
            'previous_year' => $this->kpis->covers($filter->previousYear()) ? $this->kpis->totals($filter->previousYear()) : null,
            'rows' => $rows,
        ] + ($video === null ? [] : ['video' => $video]);
    }

    /**
     * Regelstand, nach dem gezählt wurde. Eigene Prüfnetze stehen nur als Anzahl darin, weil Berichte an Werbekunden
     * gehen.
     *
     * @return array<string, mixed>
     */
    public function rules(string $period): array
    {
        $bits = $this->db->fetchOne('SELECT ipv6_prefix_bits FROM stats_listener_keys WHERE period = ?', [$period]);

        return [
            'min_session_duration_seconds' => $this->settings->int('stats.min_session_duration'),
            // Hördauer je Sitzung, die im Zeitraum lief. Fassungen ohne diese Angabe teilten durch die begonnenen Sitzungen.
            'average_duration_basis' => 'active_sessions',
            'session_merge_gap_seconds' => $this->settings->int('stats.session_merge_gap'),
            'bot_patterns' => $this->settings->list('stats.bot_patterns'),
            'bot_exceptions' => $this->settings->list('stats.bot_exceptions'),
            'exclude_missing_user_agent' => $this->settings->get('stats.exclude_missing_user_agent') === true,
            'excluded_asns' => $this->settings->list('stats.excluded_asns'),
            'excluded_networks_count' => \count($this->settings->list('stats.excluded_networks')),
            'platform_patterns' => $this->settings->list('stats.platform_patterns'),
            'default_channel' => $this->settings->string('stats.default_channel'),
            // null: In diesem Monat zählte die ganze Adresse.
            'ipv6_prefix_bits' => is_numeric($bits) ? (int) $bits : null,
        ];
    }
}
