<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use App\Accounts\Domain\User;
use App\Shared\Application\ApiException;
use App\Shared\Presentation\JsonInput;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Verlangt für heikle Änderungen am eigenen Konto noch einmal das Passwort. Wer nur an einem offenen Browser sitzt, kann
 * das Konto so nicht übernehmen.
 */
final readonly class PasswordConfirmation
{
    public const FIELD = 'current_password';

    public function __construct(private UserPasswordHasherInterface $hasher, private LoginThrottle $throttle)
    {
    }

    public function require(User $user, JsonInput $input): void
    {
        $key = 'password_confirmation|'.$user->id()->toRfc4122();
        if ($this->throttle->isBlocked($key)) {
            throw new ApiException(429, 'too_many_attempts', sprintf('Zu viele Versuche mit einem falschen Passwort. Warte %d Minuten und versuch es dann noch einmal.', $this->throttle->windowMinutes()));
        }
        $password = $input->raw(self::FIELD);
        if (!\is_string($password) || $password === '') {
            $message = 'Bitte gib dein aktuelles Passwort ein.';
            throw ApiException::invalid($message, [self::FIELD => $message]);
        }
        if (!$this->hasher->isPasswordValid($user, $password)) {
            $this->throttle->recordFailure($key);
            $message = 'Das aktuelle Passwort stimmt nicht. Weißt du es nicht mehr, melde dich ab und setze es über „Passwort vergessen“ neu.';
            throw ApiException::invalid($message, [self::FIELD => $message]);
        }
        $this->throttle->clear($key);
    }
}
