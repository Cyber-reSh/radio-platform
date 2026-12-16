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

    public function email(): string
    {
        return $this->email;
    }

    public function station(): ?Station
    {
        return $this->station;
    }

    /** operator, station_admin oder station_team */
    public function role(): string
    {
        return $this->role;
    }

    public function invitedBy(): ?User
    {
        return $this->invitedBy;
    }

    public function expiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isUsable(\DateTimeImmutable $now): bool
    {
        return $this->acceptedAt === null && $now < $this->expiresAt;
    }

    public function accept(\DateTimeImmutable $at): void
    {
        $this->acceptedAt = $at;
    }
}
