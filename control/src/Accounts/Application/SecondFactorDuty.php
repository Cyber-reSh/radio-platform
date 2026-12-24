<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Pflicht zum zweiten Faktor für Betreiber (Einstellung `auth.operators_need_second_factor`). Erfüllt ist sie mit einer
 * eingerichteten App oder mit einer Anmeldung per Passkey, denn der prüft Gerät und Person schon zusammen.
 */
final readonly class SecondFactorDuty
{
    private const SESSION_KEY = 'login_method';
    private const PASSKEY = 'passkey';

    public function __construct(
        private SettingsRegistry $settings,
        private SecondFactors $secondFactors,
        private RequestStack $requests,
    ) {
    }

    /** Merkt sich in der Sitzung, auf welchem Weg sie entstand. */
    public function rememberMethod(string $method): void
    {
        $this->requests->getSession()->set(self::SESSION_KEY, $method);
    }

    public function isOpen(User $user): bool
    {
        return $user->isOperator()
            && $this->settings->get('auth.operators_need_second_factor') === true
            && $this->requests->getSession()->get(self::SESSION_KEY) !== self::PASSKEY
            && $this->secondFactors->of($user) === null;
    }
}
