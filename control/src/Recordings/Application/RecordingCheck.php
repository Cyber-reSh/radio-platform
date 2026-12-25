<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use App\Accounts\Domain\User;
use App\Recordings\Domain\RecordingAlert;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\Mailer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Mail an alle Betreiber, wenn ein eingeschalteter Mitschnitt steht, und Entwarnung, sobald alle wieder laufen. Steht er
 * weiter, erinnert die Mail im Abstand von `alerts.recording_repeat_hours`; ein weiterer Sender meldet sich sofort.
 */
final readonly class RecordingCheck
{
    public function __construct(
        private EntityManagerInterface $em,
        private Mailer $mailer,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private RecordingHealth $health,
    ) {
    }

    /** @return string|null Art der verschickten Mail */
    public function run(): ?string
    {
        $now = $this->clock->now();
        $outages = $this->health->outages($now);
        $last = $this->em->getRepository(RecordingAlert::class)->findOneBy([], ['sentAt' => 'DESC', 'id' => 'DESC']);
        $open = $last?->kind() === RecordingAlert::STALLED ? $last : null;

        if ($outages !== []) {
            $repeat = $this->settings->int('alerts.recording_repeat_hours');
            $known = $open !== null && array_filter($outages, static fn (RecordingOutage $o): bool => $o->overdueSince > $open->sentAt()) === [];
            if ($known && $now->getTimestamp() - $open->sentAt()->getTimestamp() < $repeat * 3600) {
                return null;
            }
            $subject = \count($outages) === 1 ? \sprintf('Der Mitschnitt von %s steht', $outages[0]->station) : \sprintf('%d Mitschnitte stehen', \count($outages));

            return $this->send(RecordingAlert::STALLED, $subject, 'recording_stalled', ['outages' => $outages, 'repeat_hours' => $repeat]);
        }
        if ($open === null || !$this->health->hasSoundSince($open->sentAt())) {
            return null;
        }

        return $this->send(RecordingAlert::RECOVERED, 'Der Mitschnitt läuft wieder', 'recording_recovered', []);
    }

    /** @param array<string, mixed> $context */
    private function send(string $kind, string $subject, string $template, array $context): ?string
    {
        $operators = $this->em->getRepository(User::class)->findBy(['isOperator' => true, 'lockedAt' => null], ['email' => 'ASC']);
        $recipients = array_map(static fn (User $user): string => $user->email(), $operators);
        if ($recipients === [] || !$this->mailer->send($recipients, $subject, $template, $context)) {
            return null;
        }
        $this->em->persist(new RecordingAlert($kind, $this->clock->now(), $recipients));
        $this->em->flush();

        return $kind;
    }
}
