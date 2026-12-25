<?php

declare(strict_types=1);

namespace App\Edges\Infrastructure;

use Symfony\Component\Security\Core\User\UserInterface;

/** Ein Edge-Server, angemeldet mit den Zugangsdaten, die control ihm ausgestellt hat. */
final readonly class EdgeUser implements UserInterface
{
    public function __construct(public string $hostname)
    {
    }

    public function getRoles(): array
    {
        return ['ROLE_EDGE'];
    }

    /** Seit Symfony 7.3 veraltet: Der Server trägt keine Zugangsdaten, die hier zu löschen wären. */
    #[\Deprecated('Seit Symfony 7.3 gibt es nichts mehr zu löschen.')]
    public function eraseCredentials(): void
    {
    }

    public function getUserIdentifier(): string
    {
        return 'edge:'.$this->hostname;
    }
}
