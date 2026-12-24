<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/** Abgelehnte Anmeldung, deren Grund die Person erfahren darf. */
final class LoginRefused extends CustomUserMessageAuthenticationException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        /** Zählt als Fehlversuch der Adresse. */
        public readonly bool $isFailure = false,
    ) {
        parent::__construct($message);
    }
}
