<?php

declare(strict_types=1);

namespace App\Recordings\Application;

/** Stand des Mitschnitts eines Senders, wie ihn der Dienst „recorder“ meldet. */
final readonly class StationRecordingReport
{
    public const RECORDING = 'recording';
    public const WAITING = 'waiting';
    public const PAUSED = 'paused';

    public function __construct(
        public string $state,
        public string $stream,
        public string $mount,
        /** Beginn des Zustands. */
        public \DateTimeImmutable $since,
        /** Grund, wenn der Mitschnitt nicht läuft. */
        public ?string $message = null,
    ) {
    }
}
