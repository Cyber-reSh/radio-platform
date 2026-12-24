<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Accounts\Domain\Membership;
use App\Alerts\Domain\AlertSent;
use App\Encoder\Application\SourceState;
use App\Encoder\Domain\SourceEvent;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\Mailer;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Alarm, wenn die Quelle eines Senders länger getrennt bleibt oder nur Stille sendet, und Entwarnung, sobald sie danach
 * zurück ist. Je Sender und Art geht innerhalb von `alerts.repeat_interval_seconds` höchstens ein Alarm raus, auch wenn
 * die Quelle flackert.
 */
final readonly class SourceDownCheck
{
    public function __construct(
        private EntityManagerInterface $em,
        private Mailer $mailer,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private SourceState $source,
    ) {
    }

    /** Prüft nach der Wartezeit, ob die Quelle seit `$disconnectedAt` getrennt blieb, und schickt dann den Alarm. */
    public function check(Station $station, \DateTimeImmutable $disconnectedAt): bool
    {
        $last = $this->source->lastConnection($station);
        if ($last === null || $last->type() !== SourceEvent::DISCONNECTED || $last->occurredAt() > $disconnectedAt) {
            return false;
        }
        if ($this->sentRecently($station, AlertSent::SOURCE_DOWN)) {
            return false;
        }

        return $this->send($station, AlertSent::SOURCE_DOWN, \sprintf('%s: Die Zuspielung ist getrennt', $station->name()), 'source_down', [
            'since' => $disconnectedAt,
            'minutes' => $this->minutesSince($disconnectedAt),
        ]);
    }

    /** Entwarnung, wenn zuletzt ein Alarm rausging und seitdem keine Entwarnung. */
    public function recovered(Station $station, \DateTimeImmutable $connectedAt): bool
    {
        return $this->allClear($station, AlertSent::SOURCE_DOWN, AlertSent::SOURCE_BACK, \sprintf('%s: Die Zuspielung läuft wieder', $station->name()), $connectedAt);
    }

    /**
     * Prüft nach der Wartezeit, ob es seit der Meldung vom `$reportedAt` still blieb, und schickt dann den Alarm. Eine
     * getrennte Quelle meldet der Alarm für die Zuspielung; eine neuere Meldung über Stille hat ihre eigene Prüfung.
     */
    public function checkSilence(Station $station, \DateTimeImmutable $reportedAt): bool
    {
        $silence = $this->source->silence($station);
        if ($silence === null || $silence->occurredAt() > $reportedAt || $this->settings->int('alerts.silence_after_seconds') === 0) {
            return false;
        }
        if ($this->sentRecently($station, AlertSent::SOURCE_SILENT)) {
            return false;
        }
        $since = $reportedAt->modify(\sprintf('-%d seconds', $silence->measuredSeconds()));

        return $this->send($station, AlertSent::SOURCE_SILENT, \sprintf('%s: Die Zuspielung sendet nur Stille', $station->name()), 'source_silent', [
            'since' => $since,
            'minutes' => $this->minutesSince($since),
        ]);
    }

    /** Entwarnung, wenn zuletzt ein Alarm wegen Stille rausging und seitdem keine Entwarnung. */
    public function soundReturned(Station $station, \DateTimeImmutable $at): bool
    {
        return $this->allClear($station, AlertSent::SOURCE_SILENT, AlertSent::SOUND_BACK, \sprintf('%s: Es kommt wieder Ton', $station->name()), $at);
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
        if ($this->sentRecently($station, AlertSent::SOURCE_REJECTED)) {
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
     * Warnung, bevor eigene Domains wegen fehlender DNS-Einträge vom Netz gehen, oder die Meldung darüber ($offline).
     * Die Wiederholsperre gilt hier nicht: Der Aufrufer meldet jeden Ausfall genau einmal.
     *
     * @param list<array{name: string, reason: string}> $hosts Domain und Grund
     */
    public function hostsMissing(Station $station, array $hosts, bool $offline): bool
    {
        $names = implode(', ', array_column($hosts, 'name'));
        $subject = \sprintf($offline ? '%s: %s vom Netz, DNS-Eintrag fehlt' : '%s: DNS-Eintrag fehlt für %s', $station->name(), $names);

        return $this->send($station, AlertSent::HOST_MISSING, mb_strimwidth($subject, 0, 160, '…'), 'host_missing', [
            'offline' => $offline,
            'hosts' => $hosts,
            'minutes' => max(1, intdiv($this->settings->int('delivery.dns_recheck_interval_seconds'), 60)),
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
            'silence_alarm' => $this->settings->int('alerts.silence_after_seconds') > 0,
            'repeat_minutes' => max(1, intdiv($this->settings->int('alerts.repeat_interval_seconds'), 60)),
        ];
    }

    /** Entwarnung mit der Vorlage `$clear`; nur die Alarme dieses Paars zählen, andere Warnungen verdecken sie nicht. */
    private function allClear(Station $station, string $alarm, string $clear, string $subject, \DateTimeImmutable $at): bool
    {
        $last = $this->lastAlert($station, $alarm, $clear);
        if ($last?->kind() !== $alarm) {
            return false;
        }

        return $this->send($station, $clear, $subject, $clear, ['since' => $at, 'down_since' => $last->sentAt()]);
    }

    private function minutesSince(\DateTimeImmutable $since): int
    {
        return max(1, intdiv($this->clock->now()->getTimestamp() - $since->getTimestamp(), 60));
    }

    private function sentRecently(Station $station, string $kind): bool
    {
        $last = $this->lastAlert($station, $kind);

        return $last !== null && $this->clock->now()->getTimestamp() - $last->sentAt()->getTimestamp() < $this->settings->int('alerts.repeat_interval_seconds');
    }

    private function lastAlert(Station $station, string ...$kinds): ?AlertSent
    {
        $alert = $this->em->getRepository(AlertSent::class)->findOneBy(['station' => $station, 'kind' => $kinds], ['sentAt' => 'DESC', 'id' => 'DESC']);

        return $alert instanceof AlertSent ? $alert : null;
    }
}
