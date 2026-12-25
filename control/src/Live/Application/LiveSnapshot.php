<?php

declare(strict_types=1);

namespace App\Live\Application;

use App\Encoder\Application\SourceState;

/**
 * Stand eines Senders aus Icecast, Agent und Ereignissen. `updatedAt` ist die letzte erfolgreiche Abfrage von Icecast.
 */
final readonly class LiveSnapshot
{
    /**
     * @param array<string, int> $listeners Hörer je Stream (Vorlage)
     */
    public function __construct(
        public array $listeners,
        public int $listenersTotal,
        public int $peakToday,
        public string $peakDay,
        public bool $sourceConnected,
        public ?string $currentTitle,
        public ?string $detectedFormat,
        public bool $sourceFormatMismatch,
        public string $encoderState,
        public int $encoderRestarts,
        public ?\DateTimeImmutable $updatedAt,
        /** Störungen im Datenstrom der Quelle in den letzten $streamErrorHours Stunden. */
        public int $streamErrors = 0,
        public int $streamErrorHours = 24,
        public ?\DateTimeImmutable $lastStreamErrorAt = null,
        /** Abgelehnte Anmeldungen der Zuspielung in den letzten $rejectedLoginHours Stunden. */
        public int $rejectedLogins = 0,
        public int $rejectedLoginHours = 24,
        public ?\DateTimeImmutable $lastRejectedAt = null,
        public ?string $lastRejectedAddress = null,
        /** Die Quelle ist verbunden und sendet nur Stille. */
        public bool $sourceSilent = false,
        /** Woran die aktuellen Einstellungen scheitern, solange der Encoder mit der vorherigen Fassung läuft. */
        public ?string $encoderFallback = null,
        /** Cover des laufenden Titels, sobald die Plattform eins gefunden hat. */
        public ?string $currentCoverUrl = null,
        /** Was gerade läuft: Zuspielung, Reservequelle oder Ersatzprogramm (SourceState::ON_AIR). */
        public string $onAir = SourceState::FALLBACK,
        /** Zustand der Reservequelle (SourceState::RESERVE_*). */
        public string $reserveState = SourceState::RESERVE_OFF,
    ) {
    }

    /** Hören die Hörer ein Programm, sei es von der Zuspielung oder von der Reservequelle? */
    public function hasProgramme(): bool
    {
        return $this->sourceConnected || $this->onAir === SourceState::RESERVE;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'listeners' => $this->listeners,
            'listeners_total' => $this->listenersTotal,
            'peak_today' => $this->peakToday,
            'peak_day' => $this->peakDay,
            'source_connected' => $this->sourceConnected,
            'current_title' => $this->currentTitle,
            'current_cover_url' => $this->currentCoverUrl,
            'detected_format' => $this->detectedFormat,
            'source_format_mismatch' => $this->sourceFormatMismatch,
            'encoder_state' => $this->encoderState,
            'encoder_restarts' => $this->encoderRestarts,
            'updated_at' => $this->updatedAt?->format(\DATE_ATOM),
            'stream_errors' => $this->streamErrors,
            'stream_error_hours' => $this->streamErrorHours,
            'last_stream_error_at' => $this->lastStreamErrorAt?->format(\DATE_ATOM),
            'rejected_logins' => $this->rejectedLogins,
            'rejected_login_hours' => $this->rejectedLoginHours,
            'last_rejected_at' => $this->lastRejectedAt?->format(\DATE_ATOM),
            'last_rejected_address' => $this->lastRejectedAddress,
            'source_silent' => $this->sourceSilent,
            'encoder_fallback' => $this->encoderFallback,
            'on_air' => $this->onAir,
            'reserve_state' => $this->reserveState,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $listeners = [];
        foreach ((array) ($data['listeners'] ?? []) as $stream => $count) {
            $listeners[(string) $stream] = (int) $count;
        }
        $updatedAt = isset($data['updated_at']) && \is_string($data['updated_at']) ? new \DateTimeImmutable($data['updated_at']) : null;

        return new self(
            $listeners,
            (int) ($data['listeners_total'] ?? 0),
            (int) ($data['peak_today'] ?? 0),
            (string) ($data['peak_day'] ?? ''),
            (bool) ($data['source_connected'] ?? false),
            isset($data['current_title']) ? (string) $data['current_title'] : null,
            isset($data['detected_format']) ? (string) $data['detected_format'] : null,
            (bool) ($data['source_format_mismatch'] ?? false),
            (string) ($data['encoder_state'] ?? LivePoller::ENCODER_UNKNOWN),
            (int) ($data['encoder_restarts'] ?? 0),
            $updatedAt,
            (int) ($data['stream_errors'] ?? 0),
            (int) ($data['stream_error_hours'] ?? 24),
            isset($data['last_stream_error_at']) && \is_string($data['last_stream_error_at']) ? new \DateTimeImmutable($data['last_stream_error_at']) : null,
            (int) ($data['rejected_logins'] ?? 0),
            (int) ($data['rejected_login_hours'] ?? 24),
            isset($data['last_rejected_at']) && \is_string($data['last_rejected_at']) ? new \DateTimeImmutable($data['last_rejected_at']) : null,
            isset($data['last_rejected_address']) && \is_string($data['last_rejected_address']) ? $data['last_rejected_address'] : null,
            (bool) ($data['source_silent'] ?? false),
            isset($data['encoder_fallback']) && \is_string($data['encoder_fallback']) ? $data['encoder_fallback'] : null,
            isset($data['current_cover_url']) && \is_string($data['current_cover_url']) ? $data['current_cover_url'] : null,
            // Ein Stand aus einer älteren Version nennt es noch nicht: Dann folgt es aus der Zuspielung.
            \is_string($data['on_air'] ?? null) ? $data['on_air'] : (($data['source_connected'] ?? false) && !($data['source_silent'] ?? false) ? SourceState::MAIN : SourceState::FALLBACK),
            \is_string($data['reserve_state'] ?? null) ? $data['reserve_state'] : SourceState::RESERVE_OFF,
        );
    }
}
