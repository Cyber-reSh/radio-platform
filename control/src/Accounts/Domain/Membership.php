<?php

declare(strict_types=1);

namespace App\Accounts\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'memberships')]
#[ORM\UniqueConstraint(name: 'memberships_user_station_key', columns: ['user_id', 'station_id'])]
class Membership
{
    public const ROLE_STATION_ADMIN = 'station_admin';
    public const ROLE_STATION_TEAM = 'station_team';
    /** Werbekunde: sieht nur die Mediadaten (Fassungen abgeschlossener Monate) dieses Senders. */
    public const ROLE_ADVERTISER = 'advertiser';
    public const ROLES = [self::ROLE_STATION_ADMIN, self::ROLE_STATION_TEAM, self::ROLE_ADVERTISER];
    public const ROLE_LABELS = [self::ROLE_STATION_ADMIN => 'Sender-Admin', self::ROLE_STATION_TEAM => 'Sender-Team', self::ROLE_ADVERTISER => 'Werbekunde'];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'memberships')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 20)]
        private string $role,
        \DateTimeImmutable $createdAt,
    ) {
        if (!\in_array($role, self::ROLES, true)) {
            throw new \InvalidArgumentException('Unbekannte Rolle '.$role);
        }
        $this->id = Uuid::v7();
        $this->createdAt = $createdAt;
    }

    public function user(): User
    {
        return $this->user;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function role(): string
    {
        return $this->role;
    }

    public function changeRole(string $role): void
    {
        if (!\in_array($role, self::ROLES, true)) {
            throw new \InvalidArgumentException('Unbekannte Rolle '.$role);
        }
        $this->role = $role;
    }
}
