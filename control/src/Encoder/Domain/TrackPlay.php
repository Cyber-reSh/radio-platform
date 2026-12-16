<?php

declare(strict_types=1);

namespace App\Encoder\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Ein gespielter Titel, genau so gespeichert, wie das Sendeprogramm ihn schickt (für spätere Meldungen an GEMA und GVL).
 */
#[ORM\Entity]
#[ORM\Table(name: 'track_plays')]
#[ORM\Index(name: 'track_plays_station_started_idx', columns: ['station_id', 'started_at'])]
class TrackPlay
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    /** @param array<string, string> $extra */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $startedAt,
        #[ORM\Column(type: Types::TEXT)]
        private string $rawTitle,
        #[ORM\Column(length: 500, nullable: true)]
        private ?string $artist,
        #[ORM\Column(length: 500, nullable: true)]
        private ?string $title,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $extra,
    ) {
        $this->id = Uuid::v7();
    }

    public function end(\DateTimeImmutable $at): void
    {
        if ($this->endedAt === null) {
            $this->endedAt = $at;
        }
    }

    public function startedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function endedAt(): ?\DateTimeImmutable
    {
        return $this->endedAt;
    }

    public function rawTitle(): string
    {
        return $this->rawTitle;
    }

    public function artist(): ?string
    {
        return $this->artist;
    }

    public function title(): ?string
    {
        return $this->title;
    }

    public function display(): string
    {
        if ($this->artist !== null && $this->title !== null) {
            return $this->artist.' - '.$this->title;
        }

        return $this->rawTitle;
    }
}
