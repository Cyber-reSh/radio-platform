<?php

declare(strict_types=1);

namespace App\Encoder\Domain;

use App\Stations\Domain\Station;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'source_events')]
#[ORM\Index(name: 'source_events_station_time_idx', columns: ['station_id', 'occurred_at'])]
class SourceEvent
{
    public const CONNECTED = 'source_connected';
    public const DISCONNECTED = 'source_disconnected';
    public const REJECTED = 'source_rejected';
    public const METADATA = 'metadata';
    /** Fehler im Datenstrom der Quelle (etwa ein kaputtes Paket); der Encoder startet danach neu. */
    public const STREAM_ERROR = 'stream_error';
    /** Die Quelle sendet nur Stille; „seconds“ in den Daten nennt, wie lange der Encoder sie schon misst. */
    public const SILENCE_STARTED = 'silence_started';
    /** Es kommt Ton. Der Encoder meldet das auch nach jedem Verbinden mit dem ersten Ton. */
    public const SILENCE_ENDED = 'silence_ended';
    /** Dieselben Meldungen für die Reservequelle; abgelehnte Anmeldungen kommen als REJECTED mit „access“ = „reserve“. */
    public const RESERVE_CONNECTED = 'reserve_connected';
    public const RESERVE_DISCONNECTED = 'reserve_disconnected';
    public const RESERVE_SILENCE_STARTED = 'reserve_silence_started';
    public const RESERVE_SILENCE_ENDED = 'reserve_silence_ended';
    /** Wechsel auf Sendung bei Sendern mit Reservequelle; „source“ nennt, was jetzt läuft, dazu kommt dessen Titel. */
    public const ON_AIR = 'on_air';
    /** Bild und Ton kommen an der Annahme von Video an; „protocol“ nennt den Weg (rtmp, srt), dazu die Spuren. */
    public const VIDEO_CONNECTED = 'video_connected';
    public const VIDEO_DISCONNECTED = 'video_disconnected';
    public const TYPES = [
        self::CONNECTED, self::DISCONNECTED, self::REJECTED, self::METADATA, self::STREAM_ERROR, self::SILENCE_STARTED, self::SILENCE_ENDED,
        self::RESERVE_CONNECTED, self::RESERVE_DISCONNECTED, self::RESERVE_SILENCE_STARTED, self::RESERVE_SILENCE_ENDED, self::ON_AIR,
        self::VIDEO_CONNECTED, self::VIDEO_DISCONNECTED,
    ];

    /** Meldungen, aus denen folgt, ob ein Programm auf Sendung war. Sie bleiben länger gespeichert als die übrigen. */
    public const STATE_TYPES = [
        self::CONNECTED, self::DISCONNECTED, self::SILENCE_STARTED, self::SILENCE_ENDED,
        self::RESERVE_CONNECTED, self::RESERVE_DISCONNECTED, self::RESERVE_SILENCE_STARTED, self::RESERVE_SILENCE_ENDED,
    ];

    /** Ein Tag: Mehr kann der Encoder beim Melden nicht gemessen haben, größere Angaben sind Unsinn. */
    private const MAX_MEASURED_SECONDS = 86400;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** @param array<string, mixed> $data */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\Column(length: 30)]
        private string $type,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $occurredAt,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $data,
    ) {
        $this->id = Uuid::v7();
    }

    public function type(): string
    {
        return $this->type;
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    /** Wie lange der Encoder die Stille beim Melden schon gemessen hat; ohne brauchbare Angabe 0. */
    public function measuredSeconds(): int
    {
        $seconds = $this->data['seconds'] ?? null;

        return is_numeric($seconds) ? max(0, min(self::MAX_MEASURED_SECONDS, (int) $seconds)) : 0;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return $this->data;
    }
}
