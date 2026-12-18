<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Altadresse eines Senders: Host und/oder Port und Pfad, die auf einen Stream oder eine Statusseite zeigen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'host_aliases')]
#[ORM\UniqueConstraint(name: 'host_aliases_key', columns: ['host', 'port', 'path'], options: ['nulls_not_distinct' => true])]
class HostAlias
{
    public const KIND_STREAM = 'stream';
    public const KIND_STATUS = 'status';
    public const STATUS_FORMATS = ['shoutcast-7', 'shoutcast-stats', 'currentsong', 'icecast-json', 'played-html'];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 253, nullable: true)]
        private ?string $host,
        #[ORM\Column(nullable: true)]
        private ?int $port,
        #[ORM\Column(length: 255)]
        private string $path,
        #[ORM\Column(length: 10)]
        private string $targetKind,
        #[ORM\ManyToOne(targetEntity: StationStream::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?StationStream $stream,
        #[ORM\Column(length: 20, nullable: true)]
        private ?string $statusFormat,
    ) {
        $this->id = Uuid::v7();
        $this->host = $host !== null ? mb_strtolower(rtrim($host, '.')) : null;
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function host(): ?string
    {
        return $this->host;
    }

    public function port(): ?int
    {
        return $this->port;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function targetKind(): string
    {
        return $this->targetKind;
    }

    public function stream(): ?StationStream
    {
        return $this->stream;
    }

    public function statusFormat(): ?string
    {
        return $this->statusFormat;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'host' => $this->host,
            'port' => $this->port,
            'path' => $this->path,
            'target_kind' => $this->targetKind,
            'stream' => $this->stream?->template()->slug(),
            'status_format' => $this->statusFormat,
        ];
    }
}
