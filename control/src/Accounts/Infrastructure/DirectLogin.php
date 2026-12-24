<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure;

use App\Accounts\Application\LoginThrottle;
use App\Accounts\Domain\User;
use App\Shared\Application\ApiException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anmeldung ohne Passwort, nachdem ein Passkey oder ein Anmeldelink geprüft ist. Danach läuft alles wie bei der
 * Anmeldung mit Passwort: neue Sitzung, offene Einladungen, Protokoll.
 */
final readonly class DirectLogin
{
    public const LOCKED = 'Dein Konto ist gesperrt. Wende dich an den Betreiber der Plattform, er kann es wieder freigeben.';

    public function __construct(private Security $security, private LoginThrottle $throttle)
    {
    }

    /** Hält eine Adresse auf, die zu oft gescheitert ist. $method trennt die Zähler der Anmeldewege. */
    public function guard(Request $request, string $method): void
    {
        if ($this->throttle->isBlocked(self::key($request, $method))) {
            throw new ApiException(429, 'too_many_attempts', sprintf('Zu viele Versuche. Warte %d Minuten und versuch es dann noch einmal.', $this->throttle->windowMinutes()));
        }
    }

    public function recordFailure(Request $request, string $method): void
    {
        $this->throttle->recordFailure(self::key($request, $method));
    }

    public function login(Request $request, User $user, string $method): Response
    {
        if ($user->isLocked()) {
            throw new ApiException(403, 'account_locked', self::LOCKED);
        }
        $request->attributes->set(LoginAuthenticator::EMAIL_ATTRIBUTE, $user->email());
        $request->attributes->set(LoginAuthenticator::METHOD_ATTRIBUTE, $method);

        return $this->security->login($user, LoginAuthenticator::class, 'main')
            ?? throw new \LogicException('LoginAuthenticator hat die Anmeldung nicht beantwortet.');
    }

    private static function key(Request $request, string $method): string
    {
        return $method.'|'.($request->getClientIp() ?? 'unknown');
    }
}
