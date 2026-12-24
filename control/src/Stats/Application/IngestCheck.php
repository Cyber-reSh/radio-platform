<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\Mailer;
use App\Stats\Domain\IngestAlert;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Mail an alle Betreiber, wenn keine Hörerdaten mehr ankommen, und Entwarnung, sobald wieder welche da sind. Bleiben sie
 * aus, erinnert die Mail im Abstand von `alerts.ingest_repeat_hours`. Räumt dabei abgelaufene gescheiterte Lieferungen weg.
 */
final readonly class IngestCheck
{
    public function __construct(
        private EntityManagerInterface $em,
        private Mailer $mailer,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private IngestHealth $health,
        private IngestBatches $batches,
    ) {
    }

    /** @return string|null Art der verschickten Mail */
    public function run(): ?string
    {
        $this->batches->deleteExpired();
        $now = $this->clock->now();
        $report = $this->health->report($now);
        $last = $this->em->getRepository(IngestAlert::class)->findOneBy([], ['sentAt' => 'DESC', 'id' => 'DESC']);

        if ($report->isSilent()) {
            $repeat = $this->settings->int('alerts.ingest_repeat_hours');
            if ($last?->kind() === IngestAlert::SILENT && $now->getTimestamp() - $last->sentAt()->getTimestamp() < $repeat * 3600) {
                return null;
            }

            return $this->send(IngestAlert::SILENT, 'Es kommen keine Hörerdaten mehr an', 'ingest_silent', $report, ['repeat_hours' => $repeat]);
        }
        if ($last?->kind() !== IngestAlert::SILENT || $report->lastReceivedAt === null || $report->lastReceivedAt < $last->sentAt()) {
            return null;
        }

        return $this->send(IngestAlert::RECOVERED, 'Die Hörerdaten kommen wieder an', 'ingest_recovered', $report, []);
    }

    /** @param array<string, mixed> $extra */
    private function send(string $kind, string $subject, string $template, IngestReport $report, array $extra): ?string
    {
        $operators = $this->em->getRepository(User::class)->findBy(['isOperator' => true, 'lockedAt' => null], ['email' => 'ASC']);
        $recipients = array_map(static fn (User $user): string => $user->email(), $operators);
        if ($recipients === [] || !$this->mailer->send($recipients, $subject, $template, $extra + ['message' => $report->message])) {
            return null;
        }
        $this->em->persist(new IngestAlert($kind, $this->clock->now(), $recipients));
        $this->em->flush();

        return $kind;
    }
}
