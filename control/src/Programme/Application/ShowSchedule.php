<?php

declare(strict_types=1);

namespace App\Programme\Application;

use App\Programme\Domain\Show;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Rechnet den Sendeplan eines Senders in Termine um: regelmäßige Sendezeiten in Ortszeit, abzüglich ausgefallener Tage,
 * zuzüglich Ersatz- und Zusatzterminen.
 */
final readonly class ShowSchedule
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<Show> */
    public function shows(string $stationId): array
    {
        // Sendezeiten und Ausnahmen kommen gleich mit: Der Player fragt den Plan im Takt seiner Titelabfrage.
        $shows = $this->withRelated($stationId, 'slots');
        $this->withRelated($stationId, 'exceptions');

        return $shows;
    }

    /** @return list<Show> */
    private function withRelated(string $stationId, string $relation): array
    {
        /** @var list<Show> */
        return $this->em->createQueryBuilder()
            ->select('s', 'r')->from(Show::class, 's')->leftJoin('s.'.$relation, 'r')
            ->where('s.station = :station')->setParameter('station', Uuid::fromString($stationId), 'uuid')
            ->orderBy('s.name', \SortDirection::Ascending)
            ->getQuery()->getResult();
    }

    /**
     * Laufende und nächste Sendung. Laufen zwei gleichzeitig, etwa eine Sondersendung in einer regelmäßigen, gilt die
     * später begonnene.
     *
     * @return array{now: ShowOccurrence|null, next: ShowOccurrence|null}
     */
    public function nowAndNext(string $stationId, \DateTimeImmutable $now, int $lookaheadHours): array
    {
        $occurrences = $this->occurrences($stationId, $now, $now->modify(\sprintf('+%d hours', $lookaheadHours)));
        $next = null;
        foreach ($occurrences as $occurrence) {
            if ($occurrence->start > $now) {
                $next = $occurrence;
                break;
            }
        }

        return ['now' => self::runningAt($occurrences, $now), 'next' => $next];
    }

    /** @param list<ShowOccurrence> $occurrences nach Beginn sortiert */
    public static function runningAt(array $occurrences, \DateTimeImmutable $now): ?ShowOccurrence
    {
        $running = null;
        foreach ($occurrences as $occurrence) {
            if ($occurrence->start <= $now && $occurrence->end > $now) {
                $running = $occurrence;
            }
        }

        return $running;
    }

    /**
     * Termine, die [from, to) berühren, nach Beginn sortiert.
     *
     * @return list<ShowOccurrence>
     */
    public function occurrences(string $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $zone = new \DateTimeZone(date_default_timezone_get());
        $result = [];
        foreach ($this->shows($stationId) as $show) {
            $cancelled = [];
            foreach ($show->exceptions() as $exception) {
                if ($exception->cancelledDate() !== null) {
                    $cancelled[$exception->cancelledDate()->format('Y-m-d')] = true;
                }
                if ($exception->startsAt() !== null && $exception->endsAt() !== null && $exception->startsAt() < $to && $exception->endsAt() > $from) {
                    $result[] = new ShowOccurrence($show->id()->toRfc4122(), $show->name(), $exception->startsAt()->setTimezone($zone), $exception->endsAt()->setTimezone($zone), $show->description());
                }
            }
            // Ab dem Vortag, damit eine Sendung über Mitternacht in den Zeitraum hinein mitzählt.
            $day = $from->setTimezone($zone)->setTime(0, 0)->modify('-1 day');
            while ($day < $to) {
                if (!isset($cancelled[$day->format('Y-m-d')])) {
                    foreach ($show->slots() as $slot) {
                        if (!$slot->startsOn($day)) {
                            continue;
                        }
                        [$start, $end] = $slot->onDay($day);
                        // In der Stunde, die bei der Umstellung auf Sommerzeit wegfällt, bleibt keine Sendezeit übrig.
                        if ($start < $end && $start < $to && $end > $from) {
                            $result[] = new ShowOccurrence($show->id()->toRfc4122(), $show->name(), $start, $end, $show->description());
                        }
                    }
                }
                $day = $day->modify('+1 day');
            }
        }
        usort($result, static fn (ShowOccurrence $a, ShowOccurrence $b): int => [$a->start, $a->name] <=> [$b->start, $b->name]);

        return $result;
    }
}
