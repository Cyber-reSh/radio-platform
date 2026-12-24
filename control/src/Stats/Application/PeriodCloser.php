<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Stations\Domain\Station;
use App\Stats\Domain\ListenerKeyPeriod;
use App\Stats\Domain\ReportVersion;
use App\Stats\Infrastructure\SessionPartitions;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Schließt Monate ab, deren Ende stats.period_close_delay Tage zurückliegt: Je Sender mit Daten entsteht Fassung 1, danach
 * wird der Schlüssel für die Hörer-Schlüssel des Monats gelöscht. Daten, die später eintreffen, werden gezählt, ändern
 * die Fassung aber nicht; der Betrieb kann eine neue Fassung erzeugen.
 */
final readonly class PeriodCloser
{
    public function __construct(
        private EntityManagerInterface $em,
        private Connection $db,
        private ReportFigures $figures,
        private Recount $recount,
        private SessionPartitions $partitions,
        private KpiQuery $kpis,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    /** Letzter Monat („JJJJ-MM“), dessen Frist abgelaufen ist. */
    public function latestClosable(): string
    {
        $zone = new \DateTimeZone(date_default_timezone_get());
        $now = $this->clock->now()->setTimezone($zone);
        $month = $now->modify('first day of this month')->setTime(0, 0);
        $delay = $this->settings->int('stats.period_close_delay');
        // Ein Monat ist abschließbar, wenn sein Ende (Beginn des Folgemonats) plus Frist erreicht ist.
        while ($month->modify(\sprintf('+%d days', $delay)) > $now) {
            $month = $month->modify('-1 month');
        }

        return $month->modify('-1 month')->format('Y-m');
    }

    /** @return list<ReportVersion> die neu angelegten Fassungen */
    public function closeDue(): array
    {
        $latest = $this->latestClosable();
        $created = [];
        /** @var list<Station> $stations */
        $stations = $this->em->getRepository(Station::class)->findAll();
        foreach ($stations as $station) {
            $first = $this->db->fetchOne('SELECT min(hour) FROM stats_hourly WHERE station_id = ?', [$station->id()->toRfc4122()]);
            if (!\is_string($first)) {
                continue;
            }
            $period = (new \DateTimeImmutable($first))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m');
            while ($period <= $latest) {
                if ($this->current($station, $period) === null) {
                    $created[] = $this->create($station, $period, 1, null, null);
                }
                $period = ReportFigures::monthStart($period)->modify('+1 month')->format('Y-m');
            }
        }
        $this->deleteListenerKeys($latest);
        $this->em->flush();

        return $created;
    }

    /** Neue Fassung eines abgeschlossenen Monats, auf Wunsch nach den aktuellen Zählregeln neu gerechnet. */
    public function newVersion(Station $station, string $period, ?string $actor, ?string $reason, bool $recount): ReportVersion
    {
        $current = $this->current($station, $period);
        if ($current === null) {
            throw ApiException::conflict('period_open', \sprintf('Der Monat %s ist noch nicht abgeschlossen. Eine neue Fassung gibt es erst nach dem Abschluss (Frist „stats.period_close_delay“).', $period));
        }
        if ($recount) {
            $from = ReportFigures::monthStart($period);
            // Ein Monat in Ortszeit beginnt in der Ablage des UTC-Monats davor; fehlt sie, fehlen Sitzungen.
            if (!\in_array(SessionPartitions::name($from), $this->partitions->names(), true)) {
                throw ApiException::conflict('sessions_deleted', \sprintf('Die einzelnen Sitzungen aus %s sind nach der Aufbewahrungsfrist gelöscht (Einstellung „retention.session_months“), neu zählen geht deshalb nicht mehr. Leg die Fassung ohne „Nach aktuellen Regeln neu zählen“ an.', $period));
            }
            $this->recount->run($station->id()->toRfc4122(), $from, $from->modify('+1 month'));
        }
        $next = $this->create($station, $period, $current->version() + 1, $actor, $reason);
        $current->supersede($next);
        $this->em->flush();

        return $next;
    }

    /** Haben sich die Zahlen seit der Fassung geändert, etwa durch nachgelieferte Daten? */
    public function hasLateData(ReportVersion $version): bool
    {
        $from = ReportFigures::monthStart($version->period());
        $now = $this->kpis->totals(new StatsFilter($version->station()->id()->toRfc4122(), $from, $from->modify('+1 month')));
        $then = $version->figures()['totals'] ?? [];

        return !\is_array($then) || ($then['sessions'] ?? null) !== $now['sessions'] || ($then['listening_seconds'] ?? null) !== $now['listening_seconds'];
    }

    public function current(Station $station, string $period): ?ReportVersion
    {
        return $this->em->getRepository(ReportVersion::class)->findOneBy(['station' => $station, 'period' => $period, 'supersededBy' => null]);
    }

    /** @return list<ReportVersion> alle Fassungen eines Senders, neueste Monate zuerst */
    public function versions(Station $station): array
    {
        /** @var list<ReportVersion> $versions */
        $versions = $this->em->getRepository(ReportVersion::class)->findBy(['station' => $station], ['period' => 'DESC', 'version' => 'DESC']);

        return $versions;
    }

    private function create(Station $station, string $period, int $number, ?string $actor, ?string $reason): ReportVersion
    {
        $version = new ReportVersion(
            $station,
            $period,
            $number,
            $this->figures->rules($period),
            $this->figures->figures($station->id()->toRfc4122(), $period),
            $this->clock->now(),
            $actor,
            $reason,
        );
        $this->em->persist($version);

        return $version;
    }

    private function deleteListenerKeys(string $latest): void
    {
        /** @var list<ListenerKeyPeriod> $keys */
        $keys = $this->em->getRepository(ListenerKeyPeriod::class)->findBy(['deletedAt' => null]);
        foreach ($keys as $key) {
            if ($key->period() <= $latest) {
                $key->delete($this->clock->now());
            }
        }
    }
}
