<?php

declare(strict_types=1);

namespace App\Accounts\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'invitations')]
#[ORM\UniqueConstraint(name: 'invitations_token_key', columns: ['token_hash'])]
class Invitation
{
    public const ROLE_OPERATOR = 'operator';
    public const ROLE_LABELS = [self::ROLE_OPERATOR => 'Betrieb'] + Membership::ROLE_LABELS;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $acceptedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\Column(length: 64)]
        private string $tokenHash,
        #[ORM\Column(length: 180)]
        private string $email,
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?Station $station,
        #[ORM\Column(length: 20)]
        private string $role,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $invitedBy,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $expiresAt,
        \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->createdAt = $createdAt;
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function email(): string
    {
        return $this->email;
    }

    public function station(): ?Station
    {
        return $this->station;
    }

    /** operator oder eine der Rollen aus Membership::ROLES */
    public function role(): string
    {
        return $this->role;
    }

    public function roleLabel(): string
    {
        return self::ROLE_LABELS[$this->role] ?? $this->role;
    }

    public function invitedBy(): ?User
    {
        return $this->invitedBy;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function expiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /** Noch nicht angenommen, auch wenn die Frist um ist. */
    public function isOpen(): bool
    {
        return $this->acceptedAt === null;
    }

    public function isUsable(\DateTimeImmutable $now): bool
    {
        return $this->isOpen() && $now < $this->expiresAt;
    }

    public function accept(\DateTimeImmutable $at): void
    {
        $this->acceptedAt = $at;
    }
}
