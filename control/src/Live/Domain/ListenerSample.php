<?php

declare(strict_types=1);

namespace App\Live\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Hörerzahl eines Senders zu einem Zeitpunkt (Summe aller Streams). Grundlage für „zur ruhigsten Zeit“ beim Planen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'listener_samples')]
#[ORM\Index(name: 'listener_samples_station_idx', columns: ['station_id', 'sampled_at'])]
#[ORM\Index(name: 'listener_samples_sampled_idx', columns: ['sampled_at'])]
class ListenerSample
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $sampledAt,
        #[ORM\Column]
        private int $listeners,
    ) {
        $this->id = Uuid::v7();
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function sampledAt(): \DateTimeImmutable
    {
        return $this->sampledAt;
    }

    public function listeners(): int
    {
        return $this->listeners;
    }
}
