<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;

/** Hält die Aufgabe für das Gerät in der Sitzung, bis die Antwort kommt. Jede Aufgabe gilt ein Mal und nur kurz. */
final readonly class PasskeyChallenge
{
    public const REGISTER = 'register';
    public const LOGIN = 'login';

    public function __construct(private SettingsRegistry $settings, private ClockInterface $clock)
    {
    }

    /** @param self::REGISTER|self::LOGIN $purpose */
    public function remember(Request $request, string $purpose, string $options): void
    {
        $request->getSession()->set(self::key($purpose), ['options' => $options, 'expires_at' => $this->clock->now()->getTimestamp() + $this->settings->int('auth.passkey_timeout_seconds')]);
    }

    /** @param self::REGISTER|self::LOGIN $purpose */
    public function take(Request $request, string $purpose): string
    {
        $stored = $request->getSession()->remove(self::key($purpose));
        if (!\is_array($stored) || $stored['expires_at'] < $this->clock->now()->getTimestamp()) {
            throw ApiException::conflict('passkey_expired', 'Diese Anfrage an dein Gerät ist abgelaufen oder schon beantwortet. Starte den Vorgang noch einmal.');
        }

        return $stored['options'];
    }

    private static function key(string $purpose): string
    {
        return 'passkey.'.$purpose;
    }
}
