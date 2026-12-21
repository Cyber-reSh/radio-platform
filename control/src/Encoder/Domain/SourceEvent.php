<?php

declare(strict_types=1);

namespace App\Encoder\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'source_events')]
#[ORM\Index(name: 'source_events_station_time_idx', columns: ['station_id', 'occurred_at'])]
class SourceEvent
{
    public const CONNECTED = 'source_connected';
    public const DISCONNECTED = 'source_disconnected';
    public const REJECTED = 'source_rejected';
    public const METADATA = 'metadata';
    /** Fehler im Datenstrom der Quelle (etwa ein kaputtes Paket); der Encoder startet danach neu. */
    public const STREAM_ERROR = 'stream_error';
    public const TYPES = [self::CONNECTED, self::DISCONNECTED, self::REJECTED, self::METADATA, self::STREAM_ERROR];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** @param array<string, mixed> $data */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 30)]
        private string $type,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $occurredAt,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $data,
    ) {
        $this->id = Uuid::v7();
    }

    public function type(): string
    {
        return $this->type;
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return $this->data;
    }
}
