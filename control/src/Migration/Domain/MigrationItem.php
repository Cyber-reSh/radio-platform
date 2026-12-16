<?php

declare(strict_types=1);

namespace App\Migration\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Eintrag der Umzugsliste: eine Stelle, an der die alte Stream-Adresse steht und umgestellt werden muss.
 */
#[ORM\Entity]
#[ORM\Table(name: 'migration_items')]
class MigrationItem
{
    public const KINDS = ['website', 'app', 'directory', 'status', 'other'];
    public const KIND_LABELS = ['website' => 'Website', 'app' => 'App', 'directory' => 'Verzeichnis', 'status' => 'Statusabfrage', 'other' => 'Sonstiges'];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column]
    private bool $switched = false;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $switchedAt = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 120)]
        private string $label,
        #[ORM\Column(length: 500, nullable: true)]
        private ?string $url,
        #[ORM\Column(length: 20)]
        private string $kind,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private ?string $note,
    ) {
        $this->id = Uuid::v7();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function isSwitched(): bool
    {
        return $this->switched;
    }

    public function url(): ?string
    {
        return $this->url;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function note(): ?string
    {
        return $this->note;
    }

    public function update(string $label, ?string $url, string $kind, ?string $note): void
    {
        $this->label = $label;
        $this->url = $url;
        $this->kind = $kind;
        $this->note = $note;
    }

    public function markSwitched(bool $switched, \DateTimeImmutable $at): void
    {
        $this->switched = $switched;
        $this->switchedAt = $switched ? $at : null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'label' => $this->label,
            'url' => $this->url,
            'kind' => $this->kind,
            'kind_label' => self::KIND_LABELS[$this->kind] ?? $this->kind,
            'note' => $this->note,
            'switched' => $this->switched,
            'switched_at' => $this->switchedAt?->format(\DATE_ATOM),
        ];
    }
}
