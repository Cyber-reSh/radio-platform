<?php

declare(strict_types=1);

namespace App\Live\Application;

use App\Live\Domain\ListenerSample;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Legt aus frischen Live-Daten alle `planning.sample_interval_minutes` eine Hörerprobe je Sender ab und löscht Proben
 * älter als `planning.history_days`. Veraltete Live-Daten ergeben keine Probe: Sie würden als „0 Hörer“ zählen.
 */
final readonly class ListenerSampler
{
    public function __construct(
        private EntityManagerInterface $em,
        private LivePoller $poller,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    /** @return int Zahl der neuen Proben */
    public function sample(): int
    {
        $now = $this->clock->now();
        $interval = $this->settings->int('planning.sample_interval_minutes') * 60;
        $created = 0;
        /** @var list<Station> $stations */
        $stations = $this->em->getRepository(Station::class)->findBy(['enabled' => true]);
        foreach ($stations as $station) {
            $listeners = $this->freshListeners($station->slug(), $now);
            if ($listeners === null) {
                continue;
            }
            $last = $this->em->createQueryBuilder()->select('MAX(s.sampledAt)')->from(ListenerSample::class, 's')
                ->where('s.station = :station')->setParameter('station', $station->id(), 'uuid')
                ->getQuery()->getSingleScalarResult();
            // Eine Sekunde Spielraum, damit der Takt der Abfrage nicht knapp daneben liegt.
            if (\is_string($last) && $now->getTimestamp() - (new \DateTimeImmutable($last))->getTimestamp() + 1 < $interval) {
                continue;
            }
            $this->em->persist(new ListenerSample($station, $now, $listeners));
            ++$created;
        }
        $this->em->createQueryBuilder()->delete(ListenerSample::class, 's')
            ->where('s.sampledAt < :before')
            ->setParameter('before', $now->modify(\sprintf('-%d days', $this->settings->int('planning.history_days'))), 'datetimetz_immutable')
            ->getQuery()->execute();
        $this->em->flush();

        return $created;
    }

    /**
     * Summe der Hörer, wenn die Live-Daten jünger als zwei Abfrageabstände sind; sonst null.
     */
    public function freshListeners(string $slug, \DateTimeImmutable $now): ?int
    {
        $snapshot = $this->poller->snapshot($slug);
        if ($snapshot === null || $snapshot->updatedAt === null) {
            return null;
        }
        $age = $now->getTimestamp() - $snapshot->updatedAt->getTimestamp();

        return $age <= 2 * $this->settings->int('live.poll_interval_seconds') ? $snapshot->listenersTotal : null;
    }
}
