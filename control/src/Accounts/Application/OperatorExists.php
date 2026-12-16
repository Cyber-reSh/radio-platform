<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use Doctrine\DBAL\Connection;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Prüft, ob es schon einen Administrator gibt. Das Ergebnis gilt für eine Anfrage.
 */
final class OperatorExists implements ResetInterface
{
    private ?bool $exists = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function check(): bool
    {
        if ($this->exists !== true) {
            $this->exists = $this->connection->executeQuery('SELECT 1 FROM users WHERE is_operator = true LIMIT 1')->fetchOne() !== false;
        }

        return $this->exists;
    }

    public function reset(): void
    {
        $this->exists = null;
    }
}
