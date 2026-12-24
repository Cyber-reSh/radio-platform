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
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/**
 * Alarm, wenn die Quelle eines Senders länger getrennt bleibt oder nur Stille sendet, Erinnerungen im Abstand von
 * `alerts.reminder_interval_minutes`, solange das anhält, und Entwarnung, sobald sie danach zurück ist. Je Sender und Art
 * geht innerhalb von `alerts.repeat_interval_seconds` höchstens ein Alarm raus, auch wenn die Quelle flackert. Jede Meldung
 * geht als Mail raus und zusätzlich über die Kanäle des Senders (AlertChannels).
 */
final readonly class SourceDownCheck
{
    public function __construct(
        private EntityManagerInterface $em,
        private Mailer $mailer,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private SourceState $source,
        private AlertChannels $channels,
        private Environment $twig,
    ) {
    }

    /**
     * Prüft, ob die Quelle seit `$disconnectedAt` getrennt blieb, und schickt den Alarm oder die Erinnerung, sobald sie
     * fällig ist. Gibt die Sekunden bis zur nächsten Prüfung zurück, null, wenn keine mehr nötig ist.
     */
    public function check(Station $station, \DateTimeImmutable $disconnectedAt): ?int
    {
        $last = $this->source->lastConnection($station);
        if ($last === null || $last->type() !== SourceEvent::DISCONNECTED || $last->occurredAt() > $disconnectedAt) {
            return null;
        }

        return $this->alarm($station, AlertSent::SOURCE_DOWN, 'source_down', $disconnectedAt, $disconnectedAt, 'Die Zuspielung ist getrennt', 'Die Zuspielung ist weiter getrennt');
    }

    /** Entwarnung, wenn zuletzt ein Alarm rausging und seitdem keine Entwarnung. Ein verspätet gemeldetes Verbinden, auf das schon ein neuer Ausfall folgte, zählt nicht. */
    public function recovered(Station $station, \DateTimeImmutable $connectedAt): bool
    {
        return $this->source->isConnected($station) && $this->allClear($station, AlertSent::SOURCE_DOWN, AlertSent::SOURCE_BACK, \sprintf('%s: Die Zuspielung läuft wieder', $station->name()), $connectedAt);
    }

    /**
     * Prüft, ob es seit der Meldung vom `$reportedAt` still blieb, und schickt den Alarm oder die Erinnerung, sobald sie
     * fällig ist. Eine getrennte Quelle meldet der Alarm für die Zuspielung; eine neuere Meldung über Stille hat ihre
     * eigene Prüfung. Gibt die Sekunden bis zur nächsten Prüfung zurück, null, wenn keine mehr nötig ist.
     */
    public function checkSilence(Station $station, \DateTimeImmutable $reportedAt): ?int
    {
        $silence = $this->source->silence($station);
        if ($silence === null || $silence->occurredAt() > $reportedAt || $this->settings->int('alerts.silence_after_seconds') === 0) {
            return null;
        }
        $since = $reportedAt->modify(\sprintf('-%d seconds', $silence->measuredSeconds()));

        return $this->alarm($station, AlertSent::SOURCE_SILENT, 'source_silent', $reportedAt, $since, 'Die Zuspielung sendet nur Stille', 'Die Zuspielung sendet weiter nur Stille');
    }

    /** Entwarnung, wenn zuletzt ein Alarm wegen Stille rausging und seitdem keine Entwarnung. Ist es seit `$at` schon wieder still, bleibt sie aus. */
    public function soundReturned(Station $station, \DateTimeImmutable $at): bool
    {
        return $this->source->silence($station) === null && $this->allClear($station, AlertSent::SOURCE_SILENT, AlertSent::SOUND_BACK, \sprintf('%s: Es kommt wieder Ton', $station->name()), $at);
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
            'reserve_access' => ($events[0]->data()['access'] ?? null) === SourceState::RESERVE,
        ]);
    }

    /**
     * Sender, für die zuletzt gemeldet wurde, dass der Encoder mit der vorherigen Fassung läuft.
     *
     * @return array<string, true> Kennungen der Sender als Schlüssel
     */
    public function openFallbacks(): array
    {
        $rows = $this->em->getConnection()->fetchAllKeyValue(
            'SELECT DISTINCT ON (station_id) station_id, kind FROM alerts_sent WHERE kind IN (?, ?) ORDER BY station_id, sent_at DESC, id DESC',
            [AlertSent::ENCODER_FALLBACK, AlertSent::ENCODER_CURRENT],
        );

        return array_fill_keys(array_map(strval(...), array_keys($rows, AlertSent::ENCODER_FALLBACK, true)), true);
    }

    /**
     * Der Encoder eines Senders läuft mit der vorherigen Fassung seiner Einstellungen, weil die neue nicht startet
     * (`$reason`), oder wieder mit der aktuellen (null). Jeder Wechsel geht einmal raus.
     */
    public function encoderFallback(Station $station, ?string $reason): bool
    {
        $last = $this->lastAlert($station, AlertSent::ENCODER_FALLBACK, AlertSent::ENCODER_CURRENT)?->kind();
        if ($reason !== null) {
            return $last !== AlertSent::ENCODER_FALLBACK
                && $this->send($station, AlertSent::ENCODER_FALLBACK, \sprintf('%s: Die letzte Änderung läuft nicht', $station->name()), 'encoder_fallback', ['reason' => $reason]);
        }

        return $last === AlertSent::ENCODER_FALLBACK
            && $this->send($station, AlertSent::ENCODER_CURRENT, \sprintf('%s: Die aktuellen Einstellungen laufen', $station->name()), 'encoder_current', []);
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

    /** @return list<string> Alarm-Kontakte des Senders, sonst die Adressen der Sender-Admins, deren Konto offen ist */
    public function recipients(Station $station): array
    {
        if ($station->alertEmails() !== []) {
            return $station->alertEmails();
        }
        /** @var list<Membership> $admins */
        $admins = array_filter(
            $this->em->getRepository(Membership::class)->findBy(['station' => $station, 'role' => Membership::ROLE_STATION_ADMIN]),
            static fn (Membership $m): bool => !$m->user()->isLocked(),
        );

        return array_values(array_unique(array_map(static fn (Membership $m): string => $m->user()->email(), $admins)));
    }

    /**
     * Alarm oder Erinnerung für einen Zustand, der seit `$since` besteht und zu `$reportedAt` gemeldet wurde.
     *
     * @return int|null Sekunden bis zur nächsten Prüfung; null, wenn für diesen Zustand nichts mehr zu melden ist
     */
    private function alarm(Station $station, string $kind, string $template, \DateTimeImmutable $reportedAt, \DateTimeImmutable $since, string $subject, string $reminderSubject): ?int
    {
        $repeat = $this->settings->int('alerts.repeat_interval_seconds');
        $reminder = $this->reminderSeconds();
        $last = $this->lastAlert($station, $kind);
        $reported = $last !== null && $last->sentAt() >= $reportedAt;
        if ($reported && $reminder === null) {
            return null;
        }
        $wait = $last === null ? 0 : $last->sentAt()->getTimestamp() + ($reported ? $reminder : $repeat) - $this->clock->now()->getTimestamp();
        if ($wait > 0) {
            return $wait;
        }
        $sent = $this->send($station, $kind, \sprintf('%s: %s', $station->name(), $reported ? $reminderSubject : $subject), $template, [
            'since' => $since,
            'duration' => $this->durationSince($since),
        ]);

        // Ohne Empfänger oder bei einem Ausfall des Mailservers bleibt der Alarm offen; der nächste Versuch folgt später.
        return $sent ? $reminder : $repeat;
    }

    /** Abstand der Erinnerungen, nie kürzer als der Abstand zwischen Alarmen; null, wenn sie abgeschaltet sind. */
    private function reminderSeconds(): ?int
    {
        $minutes = $this->settings->int('alerts.reminder_interval_minutes');

        return $minutes === 0 ? null : max($minutes * 60, $this->settings->int('alerts.repeat_interval_seconds'));
    }

    /**
     * Gibt zurück, ob der Versand per E-Mail gelang. Sonst zählt der Alarm erst, wenn er über einen Kanal ankam; das
     * entscheidet sich im Worker, bis dahin bleibt er für den Aufrufer offen.
     *
     * @param array<string, mixed> $extra
     */
    private function send(Station $station, string $kind, string $subject, string $template, array $extra): bool
    {
        $recipients = $this->recipients($station);
        $context = $this->context($station, $extra);
        $mailed = $recipients !== [] && $this->mailer->send($recipients, $subject, $template, $context);
        $id = Uuid::v7();
        if ($mailed) {
            $this->em->persist(new AlertSent($station, $kind, $this->clock->now(), $recipients, $id));
            $this->em->flush();
        }
        $this->channels->announce($station, $id, $this->notice($kind, $subject, $context), $mailed);

        return $mailed;
    }

    /** Testalarm für einen Kanal. */
    public function testNotice(Station $station): AlertNotice
    {
        return $this->notice(AlertNotice::TEST, \sprintf('%s: Testalarm', $station->name()), $this->context($station, []));
    }

    /** @param array<string, mixed> $context */
    private function notice(string $kind, string $title, array $context): AlertNotice
    {
        return new AlertNotice($kind, $title, trim($this->twig->render('alert/short.txt.twig', $context + ['kind' => $kind])), $this->clock->now());
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function context(Station $station, array $extra): array
    {
        $zone = new \DateTimeZone(date_default_timezone_get());
        $reminder = $this->reminderSeconds();
        $format = static fn (mixed $at): mixed => $at instanceof \DateTimeImmutable ? $at->setTimezone($zone)->format('d.m.Y \u\m H:i \U\h\r') : $at;

        return array_map($format, $extra) + [
            'station' => $station->name(),
            'pull' => $station->sourceMode() === Station::SOURCE_PULL,
            'fallback' => $station->fallbackOriginalName(),
            'on_air' => $this->source->onAir($station),
            'reserve' => $this->source->reserve($station),
            'silence_alarm' => $this->settings->int('alerts.silence_after_seconds') > 0,
            'reminder' => $reminder === null ? null : ($reminder < 120 ? 'jede Minute' : \sprintf('alle %d Minuten', intdiv($reminder, 60))),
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

    /** „1 Minute“, „45 Minuten“, ab zwei Stunden „8 Stunden“, ab zwei Tagen „3 Tagen“, passend hinter „seit“. */
    private function durationSince(\DateTimeImmutable $since): string
    {
        $minutes = max(1, intdiv($this->clock->now()->getTimestamp() - $since->getTimestamp(), 60));

        return match (true) {
            $minutes === 1 => '1 Minute',
            $minutes < 120 => $minutes.' Minuten',
            $minutes < 2880 => intdiv($minutes, 60).' Stunden',
            default => intdiv($minutes, 1440).' Tagen',
        };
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
