<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Ein interner Dienst (encoder-agent, balancer, Traefik), angemeldet über sein Token.
 */
final readonly class InternalClient implements UserInterface
{
    public function __construct(private string $name)
    {
    }

    public function getRoles(): array
    {
        return ['ROLE_INTERNAL', 'ROLE_'.strtoupper($this->name)];
    }

    /** Seit Symfony 7.3 veraltet: Zugangsdaten werden in __serialize() entfernt, nicht hier. */
    #[\Deprecated('Seit Symfony 7.3 gibt es nichts mehr zu löschen.')]
    public function eraseCredentials(): void
    {
    }

    public function getUserIdentifier(): string
    {
        return 'internal:'.$this->name;
    }
}
