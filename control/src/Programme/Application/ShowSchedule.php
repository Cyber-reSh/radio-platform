<?php

declare(strict_types=1);

namespace App\Programme\Application;

use App\Programme\Domain\Show;
use App\Stations\Domain\Station;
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
        /** @var list<Show> $shows */
        $shows = $this->em->getRepository(Show::class)->findBy(['station' => $this->em->getReference(Station::class, Uuid::fromString($stationId))], ['name' => 'ASC']);

        return $shows;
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
                    $result[] = new ShowOccurrence($show->id()->toRfc4122(), $show->name(), $exception->startsAt()->setTimezone($zone), $exception->endsAt()->setTimezone($zone));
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
                        if ($start < $to && $end > $from) {
                            $result[] = new ShowOccurrence($show->id()->toRfc4122(), $show->name(), $start, $end);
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
