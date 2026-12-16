<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use Symfony\Component\Routing\Attribute\Route;

/**
 * Routen für Anmelden und Abmelden. Beantwortet werden sie von LoginAuthenticator und der Firewall, nie von hier.
 */
final class LoginRoutesController
{
    #[Route('/api/login', name: 'api_login', methods: ['POST'])]
    public function login(): never
    {
        throw new \LogicException('Die Anmeldung beantwortet LoginAuthenticator.');
    }

    #[Route('/api/logout', name: 'api_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Die Abmeldung beantwortet die Firewall.');
    }
}
