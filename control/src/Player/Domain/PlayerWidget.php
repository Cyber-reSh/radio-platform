<?php

declare(strict_types=1);

namespace App\Player\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Ein Player, den ein Sender auf fremden Seiten einbettet. Das feste src unterscheidet die Einbettungen in der
 * Statistik; die Optionen (Stil, Form, Farben, Stream …) prüft PlayerOptions.
 */
#[ORM\Entity]
#[ORM\Table(name: 'player_widgets')]
#[ORM\UniqueConstraint(name: 'player_widgets_station_src_key', columns: ['station_id', 'src'])]
class PlayerWidget
{
    /** Später dazugekommene Optionen mit ihrer Vorgabe; sie gilt auch für Player, die ohne sie gespeichert sind. */
    public const ADDED_OPTIONS = ['show' => true, 'hls' => false];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column]
    private bool $enabled = true;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** @param array<string, mixed> $options */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 40)]
        private string $src,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $options,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
        ?Uuid $id = null,
    ) {
        $this->id = $id ?? Uuid::v7();
        $this->updatedAt = $createdAt;
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function src(): string
    {
        return $this->src;
    }

    /** @return array<string, mixed> */
    public function options(): array
    {
        return $this->options + self::ADDED_OPTIONS;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /** @param array<string, mixed> $options */
    public function update(string $name, string $src, array $options, bool $enabled, \DateTimeImmutable $now): void
    {
        $this->name = $name;
        $this->src = $src;
        $this->options = $options;
        $this->enabled = $enabled;
        $this->updatedAt = $now;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'name' => $this->name,
            'src' => $this->src,
            'enabled' => $this->enabled,
            'options' => $this->options(),
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'updated_at' => $this->updatedAt->format(\DATE_ATOM),
        ];
    }
}
