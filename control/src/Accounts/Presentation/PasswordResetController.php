<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Application\LoginThrottle;
use App\Accounts\Application\PasswordPolicy;
use App\Accounts\Domain\PasswordReset;
use App\Accounts\Domain\User;
use App\Accounts\Infrastructure\LoginAuthenticator;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Application\PlatformConfig;
use App\Shared\Mail\Mailer;
use App\Shared\Mail\SpamFolderNotice;
use App\Shared\Presentation\JsonInput;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

final readonly class PasswordResetController
{
    public function __construct(
        private EntityManagerInterface $em,
        private SettingsRegistry $settings,
        private Mailer $mailer,
        private PlatformConfig $platform,
        private AuditRecorder $audit,
        private ClockInterface $clock,
        private PasswordPolicy $passwordPolicy,
        private UserPasswordHasherInterface $hasher,
        private LoginThrottle $throttle,
    ) {
    }

    #[Route('/api/password/forgot', name: 'api_password_forgot', methods: ['POST'])]
    public function forgot(Request $request): JsonResponse
    {
        $email = JsonInput::of($request)->email('email');
        $minutes = $this->settings->int('auth.password_reset_ttl_minutes');
        $throttleKey = 'reset|'.($request->getClientIp() ?? 'unknown');
        if ($this->throttle->isBlocked($throttleKey)) {
            throw new ApiException(429, 'too_many_attempts', sprintf('Zu viele Anfragen. Warte %d Minuten und versuch es dann noch einmal.', $this->throttle->windowMinutes()));
        }
        $this->throttle->recordFailure($throttleKey);

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($user !== null) {
            // Ältere offene Links verfallen, sobald ein neuer angefordert wird (Issue 64).
            $this->invalidateOpenLinks($user);
            $token = bin2hex(random_bytes(32));
            $this->em->persist(new PasswordReset(hash('sha256', $token), $user, $this->clock->now()->modify(sprintf('+%d minutes', $minutes))));
            $this->audit->record(null, 'password.reset_requested', 'user', $user->id()->toRfc4122());
            $this->em->flush();
            $this->mailer->send($email, 'Passwort zurücksetzen', 'password_reset', [
                'name' => $user->name(), 'url' => sprintf('https://%s/password/reset/%s', $this->platform->appHost, $token), 'minutes' => $minutes,
            ]);
        }

        // Dieselbe Antwort für bekannte und unbekannte Adressen, damit niemand Konten ausforschen kann.
        return new JsonResponse(['message' => SpamFolderNotice::append(sprintf('Wenn es für %s ein Konto gibt, haben wir einen Link zum Zurücksetzen geschickt. Er gilt %d Minuten.', $email, $minutes))], 202);
    }

    #[Route('/api/password/reset', name: 'api_password_reset', methods: ['POST'])]
    public function reset(Request $request): JsonResponse
    {
        $input = JsonInput::of($request);
        $token = $input->requiredString('token', 'Link', 64);
        $password = (string) $input->raw('password');
        $reset = $this->em->getRepository(PasswordReset::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        if ($reset === null || !$reset->isUsable($this->clock->now())) {
            throw ApiException::notFound('Dieser Link ist abgelaufen oder wurde schon benutzt. Fordere über „Passwort vergessen“ einen neuen an.');
        }
        if (($problem = $this->passwordPolicy->check($password)) !== null) {
            throw ApiException::invalid($problem, ['password' => $problem]);
        }
        $user = $reset->user();
        $user->setPasswordHash($this->hasher->hashPassword($user, $password));
        $reset->use($this->clock->now());
        $this->invalidateOpenLinks($user);
        $this->throttle->clear(LoginAuthenticator::accountKey($user->email()), LoginAuthenticator::ACCOUNT_LIMIT);
        $this->audit->record($user, 'password.reset', 'user', $user->id()->toRfc4122());
        $this->em->flush();

        return new JsonResponse(['message' => 'Dein Passwort ist geändert. Du kannst dich jetzt damit anmelden.']);
    }

    /** Entwertet alle noch offenen Links zum Zurücksetzen des Kontos, damit ältere Mails nichts mehr bewirken. */
    private function invalidateOpenLinks(User $user): void
    {
        $this->em->createQuery('UPDATE '.PasswordReset::class.' r SET r.usedAt = :now WHERE r.user = :user AND r.usedAt IS NULL')
            ->setParameter('now', $this->clock->now())
            ->setParameter('user', $user->id(), UuidType::NAME)
            ->execute();
    }
}
