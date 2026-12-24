<?php

declare(strict_types=1);

namespace App\Accounts\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/** Einmaliger Link, der ein Konto direkt anmeldet. Gespeichert ist nur die Prüfsumme des Tokens. */
#[ORM\Entity]
#[ORM\Table(name: 'login_links')]
#[ORM\UniqueConstraint(name: 'login_links_token_key', columns: ['token_hash'])]
#[ORM\Index(name: 'login_links_user_idx', columns: ['user_id'])]
class LoginLink
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    public function __construct(
        #[ORM\Column(length: 64)]
        private string $tokenHash,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $expiresAt,
    ) {
        $this->id = Uuid::v7();
    }

    public function user(): User
    {
        return $this->user;
    }

    public function isUsed(): bool
    {
        return $this->usedAt !== null;
    }
}
