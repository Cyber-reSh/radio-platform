<?php

declare(strict_types=1);

namespace App\UsageReports\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Nachgetragene Angaben zu einem Titel, den das Sendeprogramm unvollständig meldet. Sie gelten beim Sender für jede
 * Ausstrahlung dieses Titels und gehen den gemeldeten Angaben vor; leere Felder lassen die gemeldeten stehen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'track_details')]
#[ORM\UniqueConstraint(name: 'track_details_station_track_key', columns: ['station_id', 'track_key'])]
class TrackDetails
{
    public const FIELDS = ['artist', 'title', 'album', 'label', 'label_code', 'isrc', 'catalogue_number'];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 40)]
    private string $trackKey;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $artist = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $title = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $album = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $label = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $labelCode = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $isrc = null;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $catalogueNumber = null;

    /** Aus: Nachrichten, Jingles und andere Einträge, die kein Tonträger sind. */
    #[ORM\Column(options: ['default' => true])]
    private bool $isMusic = true;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(type: Types::TEXT)]
        private string $rawTitle,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $updatedAt,
    ) {
        $this->id = Uuid::v7();
        $this->trackKey = self::keyFor($rawTitle);
    }

    /** Derselbe Titel trotz anderer Groß- und Kleinschreibung oder Leerzeichen. */
    public static function keyFor(string $rawTitle): string
    {
        return sha1(mb_strtolower(trim(preg_replace('/\s+/u', ' ', $rawTitle) ?? $rawTitle)));
    }

    /** @param array<string, ?string> $fields Felder aus FIELDS */
    public function update(array $fields, bool $isMusic, \DateTimeImmutable $at): void
    {
        $this->artist = $fields['artist'] ?? null;
        $this->title = $fields['title'] ?? null;
        $this->album = $fields['album'] ?? null;
        $this->label = $fields['label'] ?? null;
        $this->labelCode = $fields['label_code'] ?? null;
        $this->isrc = $fields['isrc'] ?? null;
        $this->catalogueNumber = $fields['catalogue_number'] ?? null;
        $this->isMusic = $isMusic;
        $this->updatedAt = $at;
    }

    /** @return array<string, string|bool|null> */
    public function toArray(): array
    {
        return [
            'raw_title' => $this->rawTitle,
            'artist' => $this->artist,
            'title' => $this->title,
            'album' => $this->album,
            'label' => $this->label,
            'label_code' => $this->labelCode,
            'isrc' => $this->isrc,
            'catalogue_number' => $this->catalogueNumber,
            'is_music' => $this->isMusic,
        ];
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
