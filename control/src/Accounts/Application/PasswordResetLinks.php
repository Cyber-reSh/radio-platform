<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use App\Accounts\Domain\PasswordReset;
use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\AuditRecorder;
use App\Shared\Application\PlatformConfig;
use App\Shared\Mail\Mailer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;

/** Links zum Zurücksetzen des Passworts: ausstellen, verschicken und entwerten. */
final readonly class PasswordResetLinks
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

    /**
     * Schickt einen neuen Link an das Konto mit dieser Adresse; ohne Konto oder bei einem gesperrten geschieht nichts.
     *
     * @throws \RuntimeException wenn die Mail nicht rausgeht; die Warteschlange versucht es dann noch einmal
     */
    public function send(string $email): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($user === null || $user->isLocked()) {
            return;
        }
        $minutes = $this->settings->int('auth.password_reset_ttl_minutes');
        // Ältere offene Links verfallen, sobald ein neuer angefordert wird (Issue 64).
        $this->invalidateOpen($user);
        $token = bin2hex(random_bytes(32));
        $this->em->persist(new PasswordReset(hash('sha256', $token), $user, $this->clock->now()->modify(sprintf('+%d minutes', $minutes))));
        $this->audit->record(null, 'password.reset_requested', 'user', $user->id()->toRfc4122());
        $this->em->flush();
        $sent = $this->mailer->send($email, 'Passwort zurücksetzen', 'password_reset', [
            'name' => $user->name(), 'url' => sprintf('https://%s/password/reset#%s', $this->platform->appHost, $token), 'minutes' => $minutes,
        ]);
        if (!$sent) {
            throw new \RuntimeException(sprintf('Der Link zum Zurücksetzen des Passworts für das Konto %s ließ sich nicht verschicken. Prüfe MAILER_DSN; die Warteschlange versucht es noch einmal.', $user->id()->toRfc4122()));
        }
    }

    /** Entwertet alle noch offenen Links des Kontos, damit ältere Mails nichts mehr bewirken. */
    public function invalidateOpen(User $user): void
    {
        $this->em->createQuery('UPDATE '.PasswordReset::class.' r SET r.usedAt = :now WHERE r.user = :user AND r.usedAt IS NULL')
            ->setParameter('now', $this->clock->now())
            ->setParameter('user', $user->id(), UuidType::NAME)
            ->execute();
    }
}
