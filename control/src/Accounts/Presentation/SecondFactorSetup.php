<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;

/** Hält den neuen Schlüssel in der Sitzung, bis die Person ihn mit einem Code bestätigt hat. */
final readonly class SecondFactorSetup
{
    private const KEY = 'second_factor.setup';

    public function __construct(private SettingsRegistry $settings, private ClockInterface $clock)
    {
    }

    public function remember(Request $request, string $secret): void
    {
        $request->getSession()->set(self::KEY, ['secret' => $secret, 'expires_at' => $this->clock->now()->getTimestamp() + $this->settings->int('auth.second_factor_setup_minutes') * 60]);
    }

    public function secret(Request $request): string
    {
        $stored = $request->getSession()->get(self::KEY);
        if (!\is_array($stored) || $stored['expires_at'] < $this->clock->now()->getTimestamp()) {
            $this->forget($request);
            throw ApiException::conflict('second_factor_setup_expired', 'Die Einrichtung ist abgelaufen. Starte sie noch einmal und scanne den neuen QR-Code; den alten Eintrag in der App kannst du löschen.');
        }

        return $stored['secret'];
    }

    public function forget(Request $request): void
    {
        $request->getSession()->remove(self::KEY);
    }
}
