<?php

declare(strict_types=1);

namespace App\Sound\Domain;

use App\Sound\Application\SoundParameters;
use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Klang eines Senders: die Werte auf Sendung und der Entwurf, den der Vorhör-Stream spielt.
 * Ob die Bearbeitung auf Sendung an ist, steht am Sender (Station::isSoundEnabled()).
 */
#[ORM\Entity]
#[ORM\Table(name: 'station_sounds')]
class StationSound
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** @var array<string, float|bool> */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    private array $onAir;

    /** @var array<string, float|bool> */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    private array $draft;

    #[ORM\Column(length: 20)]
    private string $onAirPreset;

    #[ORM\Column(length: 20)]
    private string $draftPreset;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $appliedAt = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $appliedBy = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\OneToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
        private Station $station,
        \DateTimeImmutable $now,
    ) {
        $this->id = Uuid::v7();
        $preset = SoundParameters::initialPreset();
        $values = SoundParameters::presets()[$preset]['values'];
        $this->onAir = $values;
        $this->draft = $values;
        $this->onAirPreset = $preset;
        $this->draftPreset = $preset;
        $this->updatedAt = $now;
    }

    public function station(): Station
    {
        return $this->station;
    }

    /** @return array<string, float|bool> vollständig, mit Vorgaben für Regler, die nach dem Speichern dazukamen */
    public function onAir(): array
    {
        return SoundParameters::complete($this->onAir);
    }

    /** @return array<string, float|bool> */
    public function draft(): array
    {
        return SoundParameters::complete($this->draft);
    }

    public function onAirPreset(): string
    {
        return $this->onAirPreset;
    }

    public function draftPreset(): string
    {
        return $this->draftPreset;
    }

    public function appliedAt(): ?\DateTimeImmutable
    {
        return $this->appliedAt;
    }

    public function appliedBy(): ?string
    {
        return $this->appliedBy;
    }

    public function hasPendingDraft(): bool
    {
        return $this->draft() != $this->onAir();
    }

    /** @param array<string, float|bool> $values vollständige, geprüfte Werte */
    public function setDraft(array $values, \DateTimeImmutable $now): void
    {
        $this->draft = SoundParameters::complete($values);
        $this->draftPreset = SoundParameters::matchingPreset($this->draft);
        $this->updatedAt = $now;
    }

    /** Übernimmt den Entwurf auf Sendung. */
    public function apply(string $appliedBy, \DateTimeImmutable $now): void
    {
        $this->onAir = $this->draft();
        $this->onAirPreset = $this->draftPreset;
        $this->appliedAt = $now;
        $this->appliedBy = mb_substr($appliedBy, 0, 180);
        $this->updatedAt = $now;
    }

    /** Setzt den Entwurf auf die Werte der Sendung zurück. */
    public function discard(\DateTimeImmutable $now): void
    {
        $this->draft = $this->onAir();
        $this->draftPreset = $this->onAirPreset;
        $this->updatedAt = $now;
    }
}
