<?php

declare(strict_types=1);

namespace App\Player\Application;

use App\Programme\Application\ShowOccurrence;
use App\Programme\Application\ShowSchedule;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use Psr\Clock\ClockInterface;

/** Sendeplan für Hörer: die eingestellte Zahl von Tagen ab heute, in Ortszeit. */
final readonly class PublicSchedule
{
    public function __construct(private ShowSchedule $schedule, private SettingsRegistry $settings, private ClockInterface $clock)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(Station $station): array
    {
        [, $from, $until, $shows] = $this->load($station);

        return [
            'station' => ['name' => $station->name()],
            'from' => $from->format('Y-m-d'),
            'to' => $until->modify('-1 day')->format('Y-m-d'),
            'time_zone' => $from->getTimezone()->getName(),
            'shows' => array_map(static fn (ShowOccurrence $show): array => [
                'name' => $show->name,
                'description' => $show->description,
                'start' => $show->start->format(\DATE_ATOM),
                'end' => $show->end->format(\DATE_ATOM),
            ], $shows),
        ];
    }

    /**
     * Dieselben Tage für die Seite zum Einbetten. `until` ist die nächste Mitternacht: Dann stimmt „Heute“ nicht mehr.
     *
     * @return array{now: int, until: int, days: list<array{title: string, shows: list<array{name: string, description: string|null, start: \DateTimeImmutable, end: \DateTimeImmutable, state: string}>}>}
     */
    public function page(Station $station): array
    {
        [$now, $from, $until, $shows] = $this->load($station);
        $running = ShowSchedule::runningAt($shows, $now);
        $byDay = [];
        foreach ($shows as $show) {
            // Was gestern begann, steht heute oben, solange es noch läuft.
            if ($show->start < $from && $show->end <= $now) {
                continue;
            }
            $byDay[max($show->start, $from)->format('Y-m-d')][] = [
                'name' => $show->name,
                'description' => $show->description,
                'start' => $show->start,
                'end' => $show->end,
                'state' => $show === $running ? 'now' : ($show->end <= $now ? 'past' : 'next'),
            ];
        }
        $weekday = new \IntlDateFormatter('de_DE', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $from->getTimezone(), pattern: 'EEEE');
        $date = new \IntlDateFormatter('de_DE', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $from->getTimezone(), pattern: 'd. MMMM');
        $days = [];
        for ($day = $from, $index = 0; $day < $until; $day = $day->modify('+1 day'), ++$index) {
            $label = match ($index) {
                0 => 'Heute',
                1 => 'Morgen',
                default => (string) $weekday->format($day),
            };
            $days[] = ['title' => $label.', '.$date->format($day), 'shows' => $byDay[$day->format('Y-m-d')] ?? []];
        }

        return ['now' => $now->getTimestamp(), 'until' => $from->modify('+1 day')->getTimestamp(), 'days' => $days];
    }

    /** @return array{\DateTimeImmutable, \DateTimeImmutable, \DateTimeImmutable, list<ShowOccurrence>} jetzt, erster Tag, Tag nach dem letzten, Termine */
    private function load(Station $station): array
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $from = $now->setTime(0, 0);
        $until = $from->modify(\sprintf('+%d days', $this->settings->int('player.schedule_days')));

        return [$now, $from, $until, $this->schedule->occurrences($station->id()->toRfc4122(), $from, $until)];
    }
}
