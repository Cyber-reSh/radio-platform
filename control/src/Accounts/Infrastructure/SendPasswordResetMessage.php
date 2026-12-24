<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure;

/**
 * Auftrag, einen Link zum Zurücksetzen zu verschicken. Er entsteht für jede eingegebene Adresse, auch ohne Konto. Das
 * Token erzeugt erst der Worker, in der Warteschlange steht es nie.
 */
final readonly class SendPasswordResetMessage
{
    public function __construct(public string $email)
    {
    }
}
