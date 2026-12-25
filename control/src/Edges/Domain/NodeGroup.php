<?php

declare(strict_types=1);

namespace App\Edges\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Knotengruppe: Edge-Server gleicher Größe an einem Standort, die eas gemeinsam auf- und abbaut. Der Name steht in den
 * Namen der Server und bleibt deshalb, wie er angelegt wurde.
 */
#[ORM\Entity]
#[ORM\Table(name: 'node_groups')]
#[ORM\UniqueConstraint(name: 'node_groups_name_key', columns: ['name'])]
class NodeGroup
{
    /** Felder mit Zahlen: Schlüssel im Dokument für eas und in der API. */
    public const NUMBERS = ['capacity_tx_mbit', 'capacity_rx_mbit', 'scale_up_percent', 'scale_down_percent', 'min_active', 'max_nodes', 'min_spare', 'max_spare'];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column]
    private int $capacityTxMbit = 0;

    #[ORM\Column]
    private int $capacityRxMbit = 0;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $scaleUpPercent = 0;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $scaleDownPercent = 0;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $minActive = 0;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $maxNodes = 0;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $minSpare = 0;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $maxSpare = 0;

    #[ORM\Column(length: 32)]
    private string $serverType = '';

    #[ORM\Column(length: 32)]
    private string $location = '';

    /** @param array<string, int|string> $values Werte wie in toArray(), ohne den Namen */
    public function __construct(
        #[ORM\Column(length: 32)]
        private string $name,
        array $values,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->updatedAt = $createdAt;
        $this->apply($values);
    }

    public function name(): string
    {
        return $this->name;
    }

    /** @param array<string, int|string> $values */
    public function change(array $values, \DateTimeImmutable $now): void
    {
        $this->apply($values);
        $this->updatedAt = $now;
    }

    /** @return array<string, int|string> So steht die Gruppe im Dokument für eas. */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'capacity_tx_mbit' => $this->capacityTxMbit,
            'capacity_rx_mbit' => $this->capacityRxMbit,
            'scale_up_percent' => $this->scaleUpPercent,
            'scale_down_percent' => $this->scaleDownPercent,
            'min_active' => $this->minActive,
            'max_nodes' => $this->maxNodes,
            'min_spare' => $this->minSpare,
            'max_spare' => $this->maxSpare,
            'server_type' => $this->serverType,
            'location' => $this->location,
        ];
    }

    /** @param array<string, int|string> $values */
    private function apply(array $values): void
    {
        $this->capacityTxMbit = (int) $values['capacity_tx_mbit'];
        $this->capacityRxMbit = (int) $values['capacity_rx_mbit'];
        $this->scaleUpPercent = (int) $values['scale_up_percent'];
        $this->scaleDownPercent = (int) $values['scale_down_percent'];
        $this->minActive = (int) $values['min_active'];
        $this->maxNodes = (int) $values['max_nodes'];
        $this->minSpare = (int) $values['min_spare'];
        $this->maxSpare = (int) $values['max_spare'];
        $this->serverType = (string) $values['server_type'];
        $this->location = (string) $values['location'];
    }
}
