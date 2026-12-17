<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Ein Knoten (Origin oder Edge), der Zeilen des Zugriffsprotokolls anliefert. Angemeldet über sein Token aus INGEST_TOKENS.
 */
final readonly class IngestNode implements UserInterface
{
    public function __construct(public string $name)
    {
    }

    public function getRoles(): array
    {
        return ['ROLE_INGEST'];
    }

    public function eraseCredentials(): void
    {
    }

    public function getUserIdentifier(): string
    {
        return 'ingest:'.$this->name;
    }
}
