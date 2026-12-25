<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use Symfony\Contracts\HttpClient\ResponseInterface;

/** Laufende Aufzeichnung eines Senders im Dienst „recorder“: Verbindung zu Icecast und die Dateien dahinter. */
final class RecorderChannel
{
    public ?ResponseInterface $response = null;
    public ?StationRecorder $recorder = null;
    /** Ab dann darf der Dienst (wieder) verbinden, in Millisekunden. */
    public int $retryAtMs = 0;
    /** Letzte Daten, in Millisekunden. */
    public int $dataAtMs = 0;

    public function __construct(
        public readonly RecordingTarget $target,
        public StationRecordingReport $report,
        /** Bis hierhin reicht der Mitschnitt schon, in Millisekunden. */
        public int $recordedUntilMs,
    ) {
    }

    /** Meldet einen Zustand. Der Beginn bleibt, solange sich der Zustand nicht ändert. */
    public function report(string $state, ?string $message, \DateTimeImmutable $now): bool
    {
        if ($this->report->state === $state && $this->report->message === $message) {
            return false;
        }
        $since = $this->report->state === $state ? $this->report->since : $now;
        $this->report = new StationRecordingReport($state, $this->report->stream, $this->report->mount, $since, $message);

        return true;
    }

    /** Beendet Verbindung und Datei. */
    public function close(): void
    {
        $this->response?->cancel();
        $this->response = null;
        if ($this->recorder !== null) {
            $this->recorder->close();
            $this->recordedUntilMs = max($this->recordedUntilMs, $this->recorder->endMs() ?? 0);
            $this->recorder = null;
        }
    }
}
