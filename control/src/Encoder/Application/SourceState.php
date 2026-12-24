<?php

declare(strict_types=1);

namespace App\Encoder\Application;

use App\Encoder\Domain\SourceEvent;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Zustand der Zuspielung aus den Meldungen des Encoders: verbunden oder getrennt, mit Ton oder stumm.
 */
final readonly class SourceState
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function lastConnection(Station $station): ?SourceEvent
    {
        return $this->last($station, [SourceEvent::CONNECTED, SourceEvent::DISCONNECTED]);
    }

    public function isConnected(Station $station): bool
    {
        return $this->lastConnection($station)?->type() === SourceEvent::CONNECTED;
    }

    /**
     * Die Meldung, seit der eine verbundene Quelle nur Stille sendet; null, wenn Ton kommt oder die Quelle getrennt ist.
     * Nach dem Verbinden gilt der letzte Stand, bis der Encoder Ton oder Stille neu meldet.
     */
    public function silence(Station $station): ?SourceEvent
    {
        $last = $this->lastSoundReport($station);

        return $last?->type() === SourceEvent::SILENCE_STARTED && $this->isConnected($station) ? $last : null;
    }

    /** Die letzte Meldung, ob Ton kommt oder nur Stille. */
    public function lastSoundReport(Station $station): ?SourceEvent
    {
        return $this->last($station, [SourceEvent::SILENCE_STARTED, SourceEvent::SILENCE_ENDED]);
    }

    /** @param list<string> $types */
    private function last(Station $station, array $types): ?SourceEvent
    {
        $event = $this->em->createQueryBuilder()
            ->select('e')->from(SourceEvent::class, 'e')
            ->where('e.station = :station')->andWhere('e.type IN (:types)')
            ->setParameter('station', $station->id(), 'uuid')
            ->setParameter('types', $types)
            ->orderBy('e.occurredAt', \SortDirection::Descending)->addOrderBy('e.id', \SortDirection::Descending)->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        return $event instanceof SourceEvent ? $event : null;
    }
}
