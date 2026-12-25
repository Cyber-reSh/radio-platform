<?php

declare(strict_types=1);

namespace App\Video\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Der Videokanal eines Senders: Der Sender schickt Bild und Ton per RTMP oder SRT auf den Pfad `live/<kürzel>` und weist
 * sich mit dem Streamschlüssel aus. Gespeichert ist nur der Hash des Schlüssels.
 */
#[ORM\Entity]
#[ORM\Table(name: 'video_channels')]
#[ORM\UniqueConstraint(name: 'video_channels_station_key', columns: ['station_id'])]
#[ORM\Index(name: 'video_channels_key_hash_idx', columns: ['key_hash'])]
class VideoChannel
{
    /** Erster Teil des Pfads der Annahme; der zweite ist das Kürzel des Senders. */
    public const PATH_PREFIX = 'live';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** SHA-256 des Streamschlüssels als Hex; null, solange der Sender keinen erzeugt hat. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $keyHash = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $enabled = false;

    /**
     * Qualitäten dieses Kanals als `<höhe>:<kbit/s>`; null nimmt die Leiter der Plattform (`video.ladder`).
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $ladder = null;

    /** Seit wann Bild ankommt; null, wenn gerade niemand sendet. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $connectedAt = null;

    /** Weg der laufenden Zuspielung: rtmp oder srt. */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $connectedProtocol = null;

    /** Letzte abgelehnte Anmeldung: Das Sendeprogramm zeigt den Grund nicht, die Oberfläche schon. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastRejectedAt = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $lastRejectedCode = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->updatedAt = $createdAt;
    }

    /** Pfad der Annahme für einen Sender, etwa `live/visador`. */
    public static function pathFor(string $slug): string
    {
        return self::PATH_PREFIX.'/'.$slug;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function keyHash(): ?string
    {
        return $this->keyHash;
    }

    public function hasKey(): bool
    {
        return $this->keyHash !== null;
    }

    /** Setzt einen neuen Schlüssel; der bisherige gilt damit sofort nicht mehr. */
    public function changeKey(string $key, \DateTimeImmutable $now): void
    {
        $this->keyHash = hash('sha256', $key);
        $this->updatedAt = $now;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled, \DateTimeImmutable $now): void
    {
        $this->enabled = $enabled;
        $this->updatedAt = $now;
    }

    /** @return list<string>|null */
    public function ladder(): ?array
    {
        return $this->ladder;
    }

    /** @param list<string>|null $ladder */
    public function setLadder(?array $ladder, \DateTimeImmutable $now): void
    {
        $this->ladder = $ladder;
        $this->updatedAt = $now;
    }

    public function connectedAt(): ?\DateTimeImmutable
    {
        return $this->connectedAt;
    }

    public function connectedProtocol(): ?string
    {
        return $this->connectedProtocol;
    }

    public function connected(\DateTimeImmutable $at, ?string $protocol): void
    {
        $this->connectedAt = $at;
        $this->connectedProtocol = $protocol;
        $this->accepted();
    }

    public function disconnected(): void
    {
        $this->connectedAt = null;
        $this->connectedProtocol = null;
    }

    public function rejected(\DateTimeImmutable $at, string $code): void
    {
        $this->lastRejectedAt = $at;
        $this->lastRejectedCode = $code;
    }

    /** Eine Anmeldung mit dem richtigen Schlüssel erledigt den Hinweis auf den letzten Fehlversuch. */
    public function accepted(): void
    {
        $this->lastRejectedAt = null;
        $this->lastRejectedCode = null;
    }

    public function lastRejectedAt(): ?\DateTimeImmutable
    {
        return $this->lastRejectedAt;
    }

    public function lastRejectedCode(): ?string
    {
        return $this->lastRejectedCode;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
