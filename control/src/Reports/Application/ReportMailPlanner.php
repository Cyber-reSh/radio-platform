<?php

declare(strict_types=1);

namespace App\Reports\Application;

use App\Reports\Domain\ReportMail;
use App\Reports\Domain\ReportMailPlan;
use App\Reports\Domain\ReportRecipient;
use App\Reports\Infrastructure\SendReportMailMessage;
use App\Settings\Application\SettingsRegistry;
use App\Stats\Application\PeriodCloser;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Legt am Versandtag je Empfänger die Mail zum Vormonat an und gibt fällige Mails in Auftrag. Der Eintrag in
 * `report_mails` ist eindeutig je Empfänger und Monat; der Lauf darf deshalb beliebig oft wiederholt werden.
 */
final readonly class ReportMailPlanner
{
    public function __construct(
        private EntityManagerInterface $em,
        private PeriodCloser $closer,
        private SettingsRegistry $settings,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
    }

    /** @return int Zahl der in Auftrag gegebenen Mails */
    public function run(): int
    {
        $now = $this->clock->now();
        /** @var list<ReportMailPlan> $plans */
        $plans = $this->em->getRepository(ReportMailPlan::class)->findAll();
        foreach ($plans as $plan) {
            $this->create($plan, $now);
        }
        $this->em->flush();

        return $this->order($now);
    }

    /**
     * Nächster Versand: Zeitpunkt und Monat, um den es geht.
     *
     * @return array{at: \DateTimeImmutable, period: string}
     */
    public function next(ReportMailPlan $plan): array
    {
        $month = $this->latestDueMonth($plan, $this->clock->now())->modify('+1 month');

        return ['at' => $this->sendAt($plan, $month), 'period' => $month->modify('-1 month')->format('Y-m')];
    }

    private function create(ReportMailPlan $plan, \DateTimeImmutable $now): void
    {
        $month = $this->latestDueMonth($plan, $now);
        $sendAt = $this->sendAt($plan, $month);
        $activeSince = $plan->activeSince();
        if ($activeSince === null || $activeSince >= $sendAt) {
            return;
        }
        $period = $month->modify('-1 month')->format('Y-m');
        if ($this->closer->current($plan->station(), $period) === null) {
            return;
        }
        /** @var list<ReportRecipient> $recipients */
        $recipients = $this->em->createQuery(
            'SELECT r FROM '.ReportRecipient::class.' r
              WHERE r.station = :station AND r.unsubscribedAt IS NULL AND r.subscribedAt < :sendAt
                AND NOT EXISTS (SELECT m.id FROM '.ReportMail::class.' m WHERE m.recipient = r AND m.period = :period)',
        )->setParameter('station', $plan->station())->setParameter('period', $period)
            ->setParameter('sendAt', $sendAt, Types::DATETIMETZ_IMMUTABLE)->getResult();
        foreach ($recipients as $recipient) {
            $this->em->persist(new ReportMail($recipient, $period, $now));
        }
    }

    /**
     * Der Aufschub steht vor dem Auftrag in der Datenbank: Geht ein Auftrag verloren, folgt nach der Wartezeit ein neuer.
     * Was vor einer Pause des Versands oder einer Abmeldung liegen blieb, bleibt liegen; es trüge veraltete Zahlen.
     */
    private function order(\DateTimeImmutable $now): int
    {
        /** @var list<ReportMail> $mails */
        $mails = $this->em->createQuery(
            'SELECT m, r FROM '.ReportMail::class.' m JOIN m.recipient r
              WHERE m.sentAt IS NULL AND m.failures <= :retries AND m.nextAttemptAt <= :now
                AND r.unsubscribedAt IS NULL AND r.subscribedAt <= m.nextAttemptAt
                AND EXISTS (SELECT p.id FROM '.ReportMailPlan::class.' p WHERE p.station = r.station AND p.activeSince <= m.nextAttemptAt)
              ORDER BY m.nextAttemptAt',
        )->setParameter('retries', $this->settings->int('reports.mail_retries'))
            ->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE)->getResult();
        $retryAt = $now->modify(\sprintf('+%d minutes', $this->settings->int('reports.mail_retry_minutes')));
        foreach ($mails as $mail) {
            $mail->postpone($retryAt);
        }
        $this->em->flush();
        foreach ($mails as $mail) {
            $this->bus->dispatch(new SendReportMailMessage($mail->id()->toRfc4122()));
        }

        return \count($mails);
    }

    /** Beginn des Monats, dessen Versandtermin zuletzt erreicht wurde. */
    private function latestDueMonth(ReportMailPlan $plan, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $month = $now->setTimezone(new \DateTimeZone(date_default_timezone_get()))->modify('first day of this month')->setTime(0, 0);
        while ($this->sendAt($plan, $month) > $now) {
            $month = $month->modify('-1 month');
        }

        return $month;
    }

    /**
     * Versandtermin für den Monat vor `$month`: Versandtag und Uhrzeit, frühestens nach dem Abschluss. Mit einer langen
     * Frist liegt er erst in einem der folgenden Monate.
     */
    private function sendAt(ReportMailPlan $plan, \DateTimeImmutable $month): \DateTimeImmutable
    {
        $day = max($plan->sendDay(), $this->settings->int('stats.period_close_delay') + 1);

        return $month->modify(\sprintf('+%d days', $day - 1))->setTime($this->settings->int('reports.mail_hour'), 0);
    }
}
