<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use App\Settings\Application\SettingsRegistry;

final readonly class PasswordPolicy
{
    public function __construct(private SettingsRegistry $settings)
    {
    }

    /** Liefert eine deutsche Meldung, wenn das Passwort nicht reicht, sonst null. */
    public function check(string $password): ?string
    {
        $min = $this->settings->int('auth.password_min_length');
        if (mb_strlen($password) < $min) {
            return sprintf('Das Passwort braucht mindestens %d Zeichen. Ein Satz aus mehreren Wörtern ist leicht zu merken.', $min);
        }
        if (mb_strlen($password) > 4096) {
            return 'Das Passwort ist zu lang. Erlaubt sind höchstens 4096 Zeichen.';
        }

        return null;
    }
}
