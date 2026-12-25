<?php

declare(strict_types=1);

namespace App\Recordings\Application;

/** Zustand des Mitschnitts eines Senders für die Oberfläche und den Alarm. */
final readonly class RecordingState
{
    public const OFF = 'off';
    public const STARTING = 'starting';
    public const RECORDING = 'recording';
    public const WAITING = 'waiting';
    public const PAUSED = 'paused';
    /** Der Dienst „recorder“ meldet sich nicht. */
    public const SILENT = 'silent';

    public function __construct(public string $key, public ?string $message = null, public ?\DateTimeImmutable $since = null)
    {
    }

    /** @return array{key: string, message: ?string, since: ?string} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'message' => $this->message, 'since' => $this->since?->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(\DATE_ATOM)];
    }
}
