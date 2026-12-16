<?php

declare(strict_types=1);

namespace App\Sound\Application;

use App\Live\Domain\ListenerSample;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Vorhersage der ruhigsten Zeit in einem Fenster aus dem Hörerverlauf. Erwartet wird der Mittelwert der Proben zur
 * selben Uhrzeit (± halber Probenabstand), an gleichen Wochentagen, sobald `planning.min_history_days` solche Tage
 * vorliegen, sonst über alle Tage.
 */
final readonly class QuietestTime
{
    public const BASIS_WEEKDAY = 'weekday';
    public const BASIS_ALL_DAYS = 'all_days';

    public function __construct(
        private EntityManagerInterface $em,
        private SettingsRegistry $settings,
    ) {
    }

    /**
     * @return array{at: \DateTimeImmutable, expected_listeners: float, basis: string, days: int}|null null ohne Verlauf
     */
    public function suggest(Station $station, \DateTimeImmutable $from, \DateTimeImmutable $to): ?array
    {
        $interval = $this->settings->int('planning.sample_interval_minutes');
        $slotsPerDay = intdiv(1440, $interval) + (1440 % $interval === 0 ? 0 : 1);
        $timezone = new \DateTimeZone(date_default_timezone_get());

        /** @var array<int, array<int, list<int>>> $byWeekday Wochentag → Fach → Hörer */
        $byWeekday = [];
        /** @var array<int, list<int>> $all Fach → Hörer */
        $all = [];
        /** @var array<int, array<int, array<string, true>>> $weekdayDates Wochentag → Fach → Tage */
        $weekdayDates = [];
        /** @var array<int, array<string, true>> $allDates */
        $allDates = [];
        foreach ($this->samples($station) as $sample) {
            $local = $sample->sampledAt()->setTimezone($timezone);
            $slot = $this->slot($local, $interval, $slotsPerDay);
            $weekday = (int) $local->format('N');
            $date = $local->format('Y-m-d');
            $byWeekday[$weekday][$slot][] = $sample->listeners();
            $all[$slot][] = $sample->listeners();
            $weekdayDates[$weekday][$slot][$date] = true;
            $allDates[$slot][$date] = true;
        }
        if ($all === []) {
            return null;
        }

        $best = null;
        $minDays = $this->settings->int('planning.min_history_days');
        for ($at = $from; $at <= $to; $at = $at->modify(\sprintf('+%d minutes', $interval))) {
            $local = $at->setTimezone($timezone);
            $slot = $this->slot($local, $interval, $slotsPerDay);
            $weekday = (int) $local->format('N');
            $weekdayDays = \count($weekdayDates[$weekday][$slot] ?? []);
            if ($weekdayDays >= $minDays) {
                [$values, $basis, $days] = [$byWeekday[$weekday][$slot], self::BASIS_WEEKDAY, $weekdayDays];
            } elseif (isset($all[$slot])) {
                [$values, $basis, $days] = [$all[$slot], self::BASIS_ALL_DAYS, \count($allDates[$slot])];
            } else {
                continue;
            }
            $expected = array_sum($values) / \count($values);
            if ($best === null || $expected < $best['expected_listeners']) {
                $best = ['at' => $at, 'expected_listeners' => round($expected, 1), 'basis' => $basis, 'days' => $days];
            }
        }

        return $best;
    }

    /** Fach der Uhrzeit: Mitte des Fachs ist ein Vielfaches des Probenabstands, die Ränder liegen einen halben Abstand daneben. */
    private function slot(\DateTimeImmutable $local, int $interval, int $slotsPerDay): int
    {
        $minute = (int) $local->format('G') * 60 + (int) $local->format('i');

        return intdiv($minute + intdiv($interval, 2), $interval) % $slotsPerDay;
    }

    /** @return list<ListenerSample> */
    private function samples(Station $station): array
    {
        /** @var list<ListenerSample> */
        return $this->em->getRepository(ListenerSample::class)->findBy(['station' => $station], ['sampledAt' => 'ASC']);
    }
}
