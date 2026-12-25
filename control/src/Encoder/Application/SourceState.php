<?php

declare(strict_types=1);

namespace App\Encoder\Application;

use App\Encoder\Domain\SourceEvent;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Zustand der Zuspielung und der Reservequelle aus den Meldungen des Encoders: verbunden oder getrennt, mit Ton oder
 * stumm, und was davon gerade auf Sendung ist.
 */
final readonly class SourceState
{
    /** Was auf Sendung ist: die Zuspielung, die Reservequelle oder das Ersatzprogramm (ohne Datei Stille). */
    public const MAIN = 'main';
    public const RESERVE = 'reserve';
    public const FALLBACK = 'fallback';
    public const ON_AIR = [self::MAIN, self::RESERVE, self::FALLBACK];

    /** Zustand der Reservequelle: nicht eingerichtet, getrennt, verbunden mit nur Stille oder bereit. */
    public const RESERVE_OFF = 'off';
    public const RESERVE_DISCONNECTED = 'disconnected';
    public const RESERVE_SILENT = 'silent';
    public const RESERVE_READY = 'ready';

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

    public function reserve(Station $station): string
    {
        if (!$station->hasReserve()) {
            return self::RESERVE_OFF;
        }
        if ($this->lastReserveConnection($station)?->type() !== SourceEvent::RESERVE_CONNECTED) {
            return self::RESERVE_DISCONNECTED;
        }

        return $this->lastReserveSoundReport($station)?->type() === SourceEvent::RESERVE_SILENCE_STARTED ? self::RESERVE_SILENT : self::RESERVE_READY;
    }

    /**
     * Was gerade läuft. Mit Reservequelle meldet der Encoder jeden Wechsel; ohne sie, und bis zu seiner ersten Meldung,
     * folgt es daraus, welche Quelle verbunden ist und Ton liefert.
     */
    public function onAir(Station $station): string
    {
        $reported = $station->hasReserve() ? $this->lastChange($station)?->data()['source'] ?? null : null;
        if (\in_array($reported, self::ON_AIR, true)) {
            return $reported;
        }
        if ($this->isConnected($station) && $this->silence($station) === null) {
            return self::MAIN;
        }

        return $this->reserve($station) === self::RESERVE_READY ? self::RESERVE : self::FALLBACK;
    }

    public function lastReserveConnection(Station $station): ?SourceEvent
    {
        return $this->last($station, [SourceEvent::RESERVE_CONNECTED, SourceEvent::RESERVE_DISCONNECTED]);
    }

    public function lastReserveSoundReport(Station $station): ?SourceEvent
    {
        return $this->last($station, [SourceEvent::RESERVE_SILENCE_STARTED, SourceEvent::RESERVE_SILENCE_ENDED]);
    }

    /** Die letzte Meldung über einen Wechsel auf Sendung. */
    public function lastChange(Station $station): ?SourceEvent
    {
        return $this->last($station, [SourceEvent::ON_AIR]);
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
