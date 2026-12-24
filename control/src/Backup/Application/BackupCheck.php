<?php

declare(strict_types=1);

namespace App\Backup\Application;

use App\Accounts\Domain\User;
use App\Backup\Domain\BackupAlert;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\Mailer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Mail an alle Betreiber, wenn die Sicherung auf dem anderen Server überfällig ist, und Entwarnung, sobald wieder eine
 * gelungen ist. Bleibt sie aus, erinnert die Mail im Abstand von `alerts.backup_repeat_hours`.
 */
final readonly class BackupCheck
{
    public function __construct(
        private EntityManagerInterface $em,
        private Mailer $mailer,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private BackupMonitor $monitor,
    ) {
    }

    /** @return string|null Art der verschickten Mail */
    public function run(): ?string
    {
        if (!$this->monitor->isEnabled()) {
            return null;
        }
        $now = $this->clock->now();
        $report = $this->monitor->report($now);
        $last = $this->em->getRepository(BackupAlert::class)->findOneBy([], ['sentAt' => 'DESC', 'id' => 'DESC']);

        if ($report->isOverdue()) {
            $repeat = $this->settings->int('alerts.backup_repeat_hours');
            if ($last?->kind() === BackupAlert::OVERDUE && $now->getTimestamp() - $last->sentAt()->getTimestamp() < $repeat * 3600) {
                return null;
            }

            return $this->send(BackupAlert::OVERDUE, 'Die Sicherung auf dem anderen Server ist überfällig', 'backup_overdue', $report, ['repeat_hours' => $repeat]);
        }
        if ($last?->kind() !== BackupAlert::OVERDUE || $report->lastSuccessAt === null || $report->lastSuccessAt < $last->sentAt()) {
            return null;
        }

        return $this->send(BackupAlert::RECOVERED, 'Die Sicherung auf dem anderen Server läuft wieder', 'backup_recovered', $report, []);
    }

    /** @param array<string, mixed> $extra */
    private function send(string $kind, string $subject, string $template, BackupReport $report, array $extra): ?string
    {
        $operators = $this->em->getRepository(User::class)->findBy(['isOperator' => true, 'lockedAt' => null], ['email' => 'ASC']);
        $recipients = array_map(static fn (User $user): string => $user->email(), $operators);
        if ($recipients === [] || !$this->mailer->send($recipients, $subject, $template, $extra + ['message' => $report->message])) {
            return null;
        }
        $this->em->persist(new BackupAlert($kind, $this->clock->now(), $recipients));
        $this->em->flush();

        return $kind;
    }
}
