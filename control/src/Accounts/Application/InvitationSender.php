<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use App\Accounts\Domain\Invitation;
use App\Accounts\Domain\Membership;
use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Application\PlatformConfig;
use App\Shared\Mail\Mailer;
use App\Shared\Mail\SpamFolderNotice;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Lädt eine Adresse ins Team eines Senders oder in den Betrieb ein. Je Adresse und Sender gilt nur der neueste Link:
 * Eine weitere Einladung ersetzt die offene, sonst bliebe nach dem Zurückziehen ein älterer Link gültig (Issue 197).
 */
final readonly class InvitationSender
{
    public function __construct(
        private EntityManagerInterface $em,
        private SettingsRegistry $settings,
        private Mailer $mailer,
        private PlatformConfig $platform,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    /** @return string Meldung für die Oberfläche */
    public function invite(User $actor, string $email, string $role, ?Station $station, bool $resend = false): string
    {
        $existing = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($existing !== null) {
            return $this->addExisting($actor, $existing, $role, $station);
        }

        $token = bin2hex(random_bytes(32));
        $hours = $this->settings->int('auth.invitation_ttl_hours');
        $expiresAt = $this->clock->now()->modify(sprintf('+%d hours', $hours));
        $this->removeOpen($email, $station);
        $this->em->persist(new Invitation(hash('sha256', $token), $email, $station, $role, $actor, $expiresAt, $this->clock->now()));
        $subject = $station !== null ? 'station' : 'platform';
        if ($resend) {
            $this->audit->record($actor, 'invitation.resent', $subject, $station?->slug(), ['email' => $email, 'role' => $role]);
        } else {
            $this->audit->record($actor, 'invitation.created', $subject, $station?->slug(), ['email' => $email, 'role' => $role]);
        }
        $this->em->flush();

        $sent = $this->mailer->send($email, $station !== null ? sprintf('Einladung ins Team von %s', $station->name()) : sprintf('Einladung in den Betrieb von %s', $this->settings->string('platform.name')), 'invitation', [
            'station' => $station?->name(), 'role' => Invitation::ROLE_LABELS[$role], 'invited_by' => $actor->name(),
            'url' => sprintf('https://%s/invite#%s', $this->platform->appHost, $token),
            'expires_at' => $expiresAt, 'hours' => $hours,
        ]);
        if (!$sent) {
            throw new ApiException(502, 'mail_failed', 'Die Einladung ist angelegt, die Mail ließ sich aber nicht verschicken. Prüfe die Mail-Einstellungen des Servers (MAILER_DSN) und lade erneut ein.');
        }

        return SpamFolderNotice::append(sprintf('Wir haben %s eine Einladung geschickt. Sie gilt %d Stunden.', $email, $hours));
    }

    /** Wer schon ein Konto hat, gehört sofort dazu und braucht keinen Link. */
    private function addExisting(User $actor, User $existing, string $role, ?Station $station): string
    {
        $email = $existing->email();
        if ($station === null) {
            throw ApiException::conflict('user_exists', sprintf('Für %s gibt es schon ein Konto.', $email));
        }
        foreach ($existing->memberships() as $membership) {
            if ($membership->station()->id()->equals($station->id())) {
                throw ApiException::conflict('already_member', sprintf('%s gehört schon zum Team von %s.', $email, $station->name()));
            }
        }
        $this->removeOpen($email, $station);
        $this->em->persist(new Membership($existing, $station, $role, $this->clock->now()));
        $this->audit->record($actor, 'member.added', 'station', $station->slug(), ['user' => $email, 'role' => $role]);
        $this->em->flush();
        $this->mailer->send($email, sprintf('Du bist jetzt im Team von %s', $station->name()), 'member_added', [
            'name' => $existing->name(), 'station' => $station->name(), 'role' => Invitation::ROLE_LABELS[$role],
            'invited_by' => $actor->name(), 'url' => 'https://'.$this->platform->appHost.'/',
        ]);

        return SpamFolderNotice::append(sprintf('%s gehört jetzt zum Team von %s. Wir haben eine Mail mit dem Hinweis geschickt.', $email, $station->name()));
    }

    /** Gespeichert wird mit dem nächsten flush() des Aufrufers. */
    private function removeOpen(string $email, ?Station $station): void
    {
        foreach ($this->em->getRepository(Invitation::class)->findBy(['email' => $email, 'station' => $station, 'acceptedAt' => null]) as $invitation) {
            $this->em->remove($invitation);
        }
    }
}
