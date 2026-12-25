<?php

declare(strict_types=1);

namespace App\Stations\Domain;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'stations')]
#[ORM\UniqueConstraint(name: 'stations_slug_key', columns: ['slug'])]
#[ORM\UniqueConstraint(name: 'stations_harbor_port_key', columns: ['harbor_port'])]
class Station
{
    public const SOURCE_PUSH = 'push';
    public const SOURCE_PULL = 'pull';
    public const PROTOCOL_ICECAST = 'icecast';
    public const PROTOCOL_SHOUTCAST = 'shoutcast';
    /** Reservequelle: keine, ein zweiter Zugang für ein Sendeprogramm oder eine zweite Adresse zum Abholen. */
    public const RESERVE_OFF = 'off';
    public const RESERVE_PUSH = 'push';
    public const RESERVE_PULL = 'pull';
    public const RESERVE_MODES = [self::RESERVE_OFF, self::RESERVE_PUSH, self::RESERVE_PULL];
    /** Einhängepunkte der beiden Zugänge; sie teilen sich Adresse und Port. */
    public const SOURCE_MOUNT = '/live';
    public const RESERVE_MOUNT = '/reserve';
    public const CODECS = ['mp3', 'aac', 'other'];
    public const SLUG_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 20)]
    private string $sourceMode = self::SOURCE_PUSH;

    #[ORM\Column(length: 20)]
    private string $sourceProtocol = self::PROTOCOL_ICECAST;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $pullUrl = null;

    #[ORM\Column(type: Types::TEXT)]
    private string $sourcePasswordEncrypted = '';

    #[ORM\Column(length: 10, options: ['default' => self::RESERVE_OFF])]
    private string $reserveMode = self::RESERVE_OFF;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $reservePullUrl = null;

    /** Leer, bis die Reserve zum ersten Mal als Zugang eingerichtet wird. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $reservePasswordEncrypted = null;

    #[ORM\Column(length: 10)]
    private string $sourceCodec = 'mp3';

    #[ORM\Column(nullable: true)]
    private ?int $sourceBitrate = 128;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    private array $alertEmails = [];

    #[ORM\Column]
    private bool $sourceFormatMismatch = false;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $detectedFormat = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $fallbackOriginalName = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $fallbackUpdatedAt = null;

    #[ORM\Column]
    private bool $enabled = true;

    /** Zuspielung ohne TLS: Das Quellpasswort geht dabei lesbar übers Netz, deshalb gilt sie nur mit dieser Erlaubnis. */
    #[ORM\Column(options: ['default' => false])]
    private bool $ingestPlainAllowed = false;

    /** Klangbearbeitung auf Sendung. Sie bestimmt Skript und Durchleitung, deshalb steht sie am Sender. */
    #[ORM\Column(options: ['default' => false])]
    private bool $soundEnabled = false;

    /** HLS neben den Icecast-Streams: Der Encoder schreibt dann Segmente in den Qualitäten aus `hls.audio_ladder`. */
    #[ORM\Column(options: ['default' => false])]
    private bool $hlsEnabled = false;

    /** Mitschnitt des Programms: an oder aus, der Stream (leer: die Plattform wählt) und die Tage (leer: die Vorgabe). */
    #[ORM\Column(options: ['default' => false])]
    private bool $recordingEnabled = false;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $recordingStream = null;

    #[ORM\Column(nullable: true)]
    private ?int $recordingDays = null;

    /** Sendeplan für Hörer: als Seite zum Einbetten und als JSON auf der Hörer-Adresse. */
    #[ORM\Column(options: ['default' => false])]
    private bool $schedulePublic = false;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** @var Collection<int, StationStream> */
    #[ORM\OneToMany(targetEntity: StationStream::class, mappedBy: 'station', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => \SortDirection::Ascending])]
    private Collection $streams;

    public function __construct(
        #[ORM\Column(length: 40)]
        private string $slug,
        #[ORM\Column(length: 120)]
        private string $name,
        #[ORM\Column]
        private int $harborPort,
        \DateTimeImmutable $now,
    ) {
        if (!preg_match(self::SLUG_PATTERN, $slug)) {
            throw new \InvalidArgumentException('Ungültiges Kürzel '.$slug);
        }
        $this->id = Uuid::v7();
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->streams = new ArrayCollection();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function slug(): string
    {
        return $this->slug;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    public function harborPort(): int
    {
        return $this->harborPort;
    }

    public function sourceMode(): string
    {
        return $this->sourceMode;
    }

    public function sourceProtocol(): string
    {
        return $this->sourceProtocol;
    }

    public function pullUrl(): ?string
    {
        return $this->pullUrl;
    }

    public function configureSource(string $mode, string $protocol, ?string $pullUrl): void
    {
        $this->sourceMode = $mode;
        $this->sourceProtocol = $protocol;
        $this->pullUrl = $mode === self::SOURCE_PULL ? $pullUrl : null;
    }

    public function sourcePasswordEncrypted(): string
    {
        return $this->sourcePasswordEncrypted;
    }

    public function setSourcePasswordEncrypted(string $encrypted): void
    {
        $this->sourcePasswordEncrypted = $encrypted;
    }

    public function reserveMode(): string
    {
        return $this->reserveMode;
    }

    /** Ein Zugang ohne Passwort zählt nicht, sonst käme dort jedes Sendeprogramm auf Sendung. */
    public function hasReserve(): bool
    {
        return $this->reserveMode === self::RESERVE_PULL || ($this->reserveMode === self::RESERVE_PUSH && $this->reservePasswordEncrypted !== null);
    }

    public function reservePullUrl(): ?string
    {
        return $this->reservePullUrl;
    }

    public function configureReserve(string $mode, ?string $pullUrl): void
    {
        $this->reserveMode = $mode;
        $this->reservePullUrl = $mode === self::RESERVE_PULL ? $pullUrl : null;
    }

    public function reservePasswordEncrypted(): ?string
    {
        return $this->reservePasswordEncrypted;
    }

    public function setReservePasswordEncrypted(string $encrypted): void
    {
        $this->reservePasswordEncrypted = $encrypted;
    }

    /** Verbindet sich ein Sendeprogramm mit der Plattform, sei es als Zuspielung oder als Reserve? */
    public function acceptsPush(): bool
    {
        return $this->sourceMode === self::SOURCE_PUSH || $this->reserveMode === self::RESERVE_PUSH;
    }

    public function sourceCodec(): string
    {
        return $this->sourceCodec;
    }

    public function sourceBitrate(): ?int
    {
        return $this->sourceBitrate;
    }

    public function declareSourceFormat(string $codec, ?int $bitrate): void
    {
        $this->sourceCodec = $codec;
        $this->sourceBitrate = $bitrate;
        $this->sourceFormatMismatch = false;
    }

    /** @return list<string> */
    public function alertEmails(): array
    {
        return $this->alertEmails;
    }

    /** @param list<string> $emails */
    public function setAlertEmails(array $emails): void
    {
        $this->alertEmails = $emails;
    }

    public function sourceFormatMismatch(): bool
    {
        return $this->sourceFormatMismatch;
    }

    public function detectedFormat(): ?string
    {
        return $this->detectedFormat;
    }

    public function recordDetectedFormat(?string $detected, bool $mismatch): void
    {
        $this->detectedFormat = $detected;
        $this->sourceFormatMismatch = $mismatch;
    }

    public function fallbackOriginalName(): ?string
    {
        return $this->fallbackOriginalName;
    }

    public function fallbackUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->fallbackUpdatedAt;
    }

    public function recordFallback(?string $originalName, ?\DateTimeImmutable $at): void
    {
        $this->fallbackOriginalName = $originalName;
        $this->fallbackUpdatedAt = $at;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function isIngestPlainAllowed(): bool
    {
        return $this->ingestPlainAllowed;
    }

    public function setIngestPlainAllowed(bool $allowed): void
    {
        $this->ingestPlainAllowed = $allowed;
    }

    public function isSoundEnabled(): bool
    {
        return $this->soundEnabled;
    }

    public function setSoundEnabled(bool $enabled): void
    {
        $this->soundEnabled = $enabled;
    }

    public function isHlsEnabled(): bool
    {
        return $this->hlsEnabled;
    }

    public function setHlsEnabled(bool $enabled): void
    {
        $this->hlsEnabled = $enabled;
    }

    public function isRecordingEnabled(): bool
    {
        return $this->recordingEnabled;
    }

    public function recordingStream(): ?string
    {
        return $this->recordingStream;
    }

    public function recordingDays(): ?int
    {
        return $this->recordingDays;
    }

    public function configureRecording(bool $enabled, ?string $stream, ?int $days): void
    {
        $this->recordingEnabled = $enabled;
        $this->recordingStream = $stream;
        $this->recordingDays = $days;
    }

    public function isSchedulePublic(): bool
    {
        return $this->schedulePublic;
    }

    public function publishSchedule(bool $public): void
    {
        $this->schedulePublic = $public;
    }

    public function touch(\DateTimeImmutable $now): void
    {
        $this->updatedAt = $now;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** @return list<StationStream> */
    public function streams(): array
    {
        return array_values($this->streams->toArray());
    }

    public function addStream(StationStream $stream): void
    {
        $this->streams->add($stream);
    }

    public function stream(string $templateSlug): ?StationStream
    {
        foreach ($this->streams as $stream) {
            if ($stream->template()->slug() === $templateSlug) {
                return $stream;
            }
        }

        return null;
    }
}
