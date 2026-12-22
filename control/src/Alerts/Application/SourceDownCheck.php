<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Accounts\Domain\Membership;
use App\Alerts\Domain\AlertSent;
use App\Encoder\Domain\SourceEvent;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\Mailer;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Alarm, wenn die Quelle eines Senders länger getrennt bleibt, und Entwarnung, sobald sie nach einem Alarm zurück ist.
 * Je Sender geht innerhalb von `alerts.repeat_interval_seconds` höchstens ein Alarm raus, auch wenn die Quelle flackert.
 */
final readonly class SourceDownCheck
{
    public function __construct(
        private EntityManagerInterface $em,
        private Mailer $mailer,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    /** Prüft nach der Wartezeit, ob die Quelle seit `$disconnectedAt` getrennt blieb, und schickt dann den Alarm. */
    public function check(Station $station, \DateTimeImmutable $disconnectedAt): bool
    {
        $last = $this->lastConnectionEvent($station);
        if ($last === null || $last->type() !== SourceEvent::DISCONNECTED || $last->occurredAt() > $disconnectedAt) {
            return false;
        }
        $now = $this->clock->now();
        $lastAlarm = $this->lastAlert($station, AlertSent::SOURCE_DOWN);
        if ($lastAlarm !== null && $now->getTimestamp() - $lastAlarm->sentAt()->getTimestamp() < $this->settings->int('alerts.repeat_interval_seconds')) {
            return false;
        }

        return $this->send($station, AlertSent::SOURCE_DOWN, \sprintf('%s: Die Zuspielung ist getrennt', $station->name()), 'source_down', [
            'since' => $disconnectedAt,
            'minutes' => max(1, intdiv($now->getTimestamp() - $disconnectedAt->getTimestamp(), 60)),
        ]);
    }

    /** Entwarnung, wenn zuletzt ein Alarm rausging und seitdem keine Entwarnung. */
    public function recovered(Station $station, \DateTimeImmutable $connectedAt): bool
    {
        $last = $this->em->getRepository(AlertSent::class)->findOneBy(['station' => $station], ['sentAt' => 'DESC']);
        if (!$last instanceof AlertSent || $last->kind() !== AlertSent::SOURCE_DOWN) {
            return false;
        }

        return $this->send($station, AlertSent::SOURCE_BACK, \sprintf('%s: Die Zuspielung läuft wieder', $station->name()), 'source_back', [
            'since' => $connectedAt,
            'down_since' => $last->sentAt(),
        ]);
    }

    /**
     * Warnung, wenn sich abgelehnte Anmeldungen der Zuspielung häufen: ab „alerts.rejected_logins_threshold“ Ablehnungen
     * innerhalb von „alerts.rejected_logins_window_seconds“, höchstens eine Mail je „alerts.repeat_interval_seconds“.
     */
    public function rejectedLogins(Station $station, \DateTimeImmutable $at): bool
    {
        $threshold = $this->settings->int('alerts.rejected_logins_threshold');
        if ($threshold <= 0) {
            return false;
        }
        $window = $this->settings->int('alerts.rejected_logins_window_seconds');
        /** @var list<SourceEvent> $events */
        $events = $this->em->createQueryBuilder()
            ->select('e')->from(SourceEvent::class, 'e')
            ->where('e.station = :station')->andWhere('e.type = :type')->andWhere('e.occurredAt > :since')
            ->setParameter('station', $station->id(), 'uuid')
            ->setParameter('type', SourceEvent::REJECTED)
            ->setParameter('since', $at->modify(\sprintf('-%d seconds', $window)), \Doctrine\DBAL\Types\Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('e.occurredAt', \SortDirection::Descending)->addOrderBy('e.id', \SortDirection::Descending)->setMaxResults($threshold)
            ->getQuery()->getResult();
        if (\count($events) < $threshold) {
            return false;
        }
        $lastAlarm = $this->lastAlert($station, AlertSent::SOURCE_REJECTED);
        if ($lastAlarm !== null && $this->clock->now()->getTimestamp() - $lastAlarm->sentAt()->getTimestamp() < $this->settings->int('alerts.repeat_interval_seconds')) {
            return false;
        }
        $count = (int) $this->em->createQueryBuilder()
            ->select('COUNT(e.id)')->from(SourceEvent::class, 'e')
            ->where('e.station = :station')->andWhere('e.type = :type')->andWhere('e.occurredAt > :since')
            ->setParameter('station', $station->id(), 'uuid')
            ->setParameter('type', SourceEvent::REJECTED)
            ->setParameter('since', $at->modify(\sprintf('-%d seconds', $window)), \Doctrine\DBAL\Types\Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()->getSingleScalarResult();
        $minutes = max(1, intdiv($window, 60));
        $address = $events[0]->data()['address'] ?? null;

        return $this->send($station, AlertSent::SOURCE_REJECTED, \sprintf('%s: Anmeldungen der Zuspielung abgelehnt', $station->name()), 'source_rejected', [
            'count' => $count,
            'window' => $minutes === 1 ? 'in der letzten Minute' : \sprintf('in den letzten %d Minuten', $minutes),
            'address' => \is_string($address) && $address !== '' ? $address : 'unbekannt',
        ]);
    }

    /**
     * Testmail an die Alarm-Kontakte. Gibt die Empfänger zurück; leer, wenn niemand erreichbar ist oder der Versand scheitert.
     *
     * @return list<string>
     */
    public function sendTest(Station $station): array
    {
        $recipients = $this->recipients($station);
        if ($recipients === [] || !$this->mailer->send($recipients, \sprintf('%s: Testalarm', $station->name()), 'alert_test', $this->context($station, []))) {
            return [];
        }

        return $recipients;
    }

    /** @return list<string> Alarm-Kontakte des Senders, sonst die Adressen der Sender-Admins */
    public function recipients(Station $station): array
    {
        if ($station->alertEmails() !== []) {
            return $station->alertEmails();
        }
        /** @var list<Membership> $admins */
        $admins = $this->em->getRepository(Membership::class)->findBy(['station' => $station, 'role' => Membership::ROLE_STATION_ADMIN]);

        return array_values(array_unique(array_map(static fn (Membership $m): string => $m->user()->email(), $admins)));
    }

    /** @param array<string, mixed> $extra */
    private function send(Station $station, string $kind, string $subject, string $template, array $extra): bool
    {
        $recipients = $this->recipients($station);
        if ($recipients === [] || !$this->mailer->send($recipients, $subject, $template, $this->context($station, $extra))) {
            return false;
        }
        $this->em->persist(new AlertSent($station, $kind, $this->clock->now(), $recipients));
        $this->em->flush();

        return true;
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function context(Station $station, array $extra): array
    {
        $zone = new \DateTimeZone(date_default_timezone_get());
        $format = static fn (mixed $at): mixed => $at instanceof \DateTimeImmutable ? $at->setTimezone($zone)->format('d.m.Y \u\m H:i \U\h\r') : $at;

        return array_map($format, $extra) + [
            'station' => $station->name(),
            'pull' => $station->sourceMode() === Station::SOURCE_PULL,
            'fallback' => $station->fallbackOriginalName(),
            'repeat_minutes' => max(1, intdiv($this->settings->int('alerts.repeat_interval_seconds'), 60)),
        ];
    }

    private function lastConnectionEvent(Station $station): ?SourceEvent
    {
        $event = $this->em->createQueryBuilder()
            ->select('e')->from(SourceEvent::class, 'e')
            ->where('e.station = :station')->andWhere('e.type IN (:types)')
            ->setParameter('station', $station->id(), 'uuid')
            ->setParameter('types', [SourceEvent::CONNECTED, SourceEvent::DISCONNECTED])
            ->orderBy('e.occurredAt', \SortDirection::Descending)->addOrderBy('e.id', \SortDirection::Descending)->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        return $event instanceof SourceEvent ? $event : null;
    }

    private function lastAlert(Station $station, string $kind): ?AlertSent
    {
        $alert = $this->em->getRepository(AlertSent::class)->findOneBy(['station' => $station, 'kind' => $kind], ['sentAt' => 'DESC']);

        return $alert instanceof AlertSent ? $alert : null;
    }
}
