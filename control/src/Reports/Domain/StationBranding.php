<?php

declare(strict_types=1);

namespace App\Reports\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Logo und Farbe eines Senders für Mediadaten und PDF. Eigene Tabelle, damit das Logo nicht mit jedem Sender geladen
 * wird.
 */
#[ORM\Entity]
#[ORM\Table(name: 'station_brandings')]
class StationBranding
{
    public const COLOR_PATTERN = '~^#[0-9a-f]{6}$~';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** @var resource|string|null */
    #[ORM\Column(type: Types::BLOB, nullable: true)]
    private mixed $logo = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $logoType = null;

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $brandColor = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\OneToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
        private Station $station,
        \DateTimeImmutable $now,
    ) {
        $this->id = Uuid::v7();
        $this->updatedAt = $now;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function brandColor(): ?string
    {
        return $this->brandColor;
    }

    public function setBrandColor(?string $color, \DateTimeImmutable $now): void
    {
        if ($color !== null && preg_match(self::COLOR_PATTERN, $color) !== 1) {
            throw new \InvalidArgumentException('Die Farbe steht als #rrggbb, etwa #0a86ad.');
        }
        $this->brandColor = $color;
        $this->updatedAt = $now;
    }

    public function logo(): ?string
    {
        if (\is_resource($this->logo)) {
            $this->logo = (string) stream_get_contents($this->logo);
        }

        return $this->logo === null ? null : (string) $this->logo;
    }

    /** image/png oder image/svg+xml */
    public function logoType(): ?string
    {
        return $this->logoType;
    }

    public function setLogo(?string $data, ?string $type, \DateTimeImmutable $now): void
    {
        $this->logo = $data;
        $this->logoType = $data === null ? null : $type;
        $this->updatedAt = $now;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
