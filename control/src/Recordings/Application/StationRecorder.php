<?php

declare(strict_types=1);

namespace App\Recordings\Application;

/**
 * Schreibt den Stream eines Senders in Dateien, solange eine Verbindung steht. Der Ton bleibt, wie er gesendet wurde.
 *
 * Die Uhrzeit eines Rahmens ergibt sich aus der Dauer des Tons davor und dem Beginn der Verbindung. Icecast schickt neuen
 * Hörern zuerst einige Sekunden, die schon gelaufen sind; deshalb zählt die kleinste Differenz zwischen Ankunft und Tonzeit.
 * Weicht sie später dauerhaft ab, fehlte der Quelle Ton, und es beginnt eine neue Datei mit der richtigen Zeit.
 */
final class StationRecorder
{
    private readonly FrameParser $parser;
    private ?RecordingWriter $writer = null;
    /** @var list<array{string, float, float}> Rahmen, Dauer und Beginn in Millisekunden seit Beginn der Verbindung */
    private array $pending = [];
    private float $audioMs = 0.0;
    private ?int $connectedAt = null;
    /** Uhrzeit, zu der der Ton dieser Verbindung begann. */
    private ?float $origin = null;
    private float $windowMin = \INF;
    private float $checkMin = \INF;
    private int $checkedAt = 0;
    private int $nextFileMs = 0;
    private ?int $endMs = null;

    public function __construct(
        private readonly RecordingStore $store,
        private readonly string $stationId,
        private readonly string $codec,
        private readonly RecorderTiming $timing,
        /** Bis hierhin steht der Ton schon im Mitschnitt; Rahmen davor fallen weg. */
        private int $resumeAfterMs = 0,
    ) {
        $this->parser = new FrameParser($codec);
    }

    public function feed(string $bytes, int $nowMs): void
    {
        $frames = $this->parser->push($bytes);
        if ($frames === []) {
            return;
        }
        $this->connectedAt ??= $nowMs;
        foreach ($frames as [$frame, $seconds]) {
            $this->pending[] = [$frame, $seconds * 1000, $this->audioMs];
            $this->audioMs += $seconds * 1000;
        }
        $this->checkMin = min($this->checkMin, $nowMs - $this->audioMs);

        if ($this->origin === null) {
            if ($nowMs - $this->connectedAt < $this->timing->settleSeconds * 1000) {
                return;
            }
            $this->startCounting($this->checkMin, $nowMs);
        } elseif ($nowMs - $this->checkedAt >= $this->timing->clockCheckSeconds * 1000) {
            $this->compareClock($nowMs);
        }
        $this->write();
    }

    /** Beendet die laufende Datei. Danach nimmt eine neue Verbindung ein neues Objekt. */
    public function close(): void
    {
        $this->pending = [];
        $this->closeFile();
    }

    public function isWriting(): bool
    {
        return $this->writer !== null;
    }

    /** Bis hierhin reicht der Mitschnitt; null, solange diese Verbindung nichts geschrieben hat. */
    public function endMs(): ?int
    {
        return $this->writer?->endMs() ?? $this->endMs;
    }

    private function startCounting(float $origin, int $nowMs): void
    {
        $this->origin = $origin;
        $this->windowMin = $origin;
        $this->checkMin = \INF;
        $this->checkedAt = $nowMs;
    }

    private function compareClock(int $nowMs): void
    {
        if (abs($this->checkMin - (float) $this->origin) > $this->timing->maxDriftSeconds * 1000) {
            $this->closeFile();
            $this->startCounting($this->checkMin, $nowMs);

            return;
        }
        $this->windowMin = min($this->windowMin, $this->checkMin);
        $this->checkMin = \INF;
        $this->checkedAt = $nowMs;
    }

    private function write(): void
    {
        foreach ($this->pending as [$frame, $durationMs, $atMs]) {
            $time = (int) round((float) $this->origin + $atMs);
            if ($this->writer === null || $time >= $this->nextFileMs) {
                if ($this->writer === null && $time < $this->resumeAfterMs) {
                    continue;
                }
                $time = $this->rotate($time, $atMs);
            }
            $this->writer->append($frame, $durationMs);
        }
        $this->pending = [];
        $this->writer?->flush();
    }

    /** Nächste Datei. Mit ihr gilt auch der genauere Beginn aus der letzten; so summiert sich keine Abweichung der Uhren. */
    private function rotate(int $time, float $atMs): int
    {
        if ($this->writer !== null) {
            $this->closeFile();
            if (is_finite($this->windowMin)) {
                $this->origin = $this->windowMin;
                $this->windowMin = \INF;
            }
            // Rückt der Beginn dabei ein Stück zurück, bleibt es bei der vollen Stunde.
            $time = max($this->nextFileMs, (int) round((float) $this->origin + $atMs));
        }
        $time = max($time, $this->endMs ?? 0);
        $length = $this->timing->fileMinutes * 60000;
        $this->nextFileMs = (intdiv($time, $length) + 1) * $length;
        $this->writer = $this->store->create($this->stationId, $this->codec, $time);

        return $time;
    }

    private function closeFile(): void
    {
        if ($this->writer === null) {
            return;
        }
        $this->endMs = $this->writer->endMs();
        $this->writer->close();
        $this->writer = null;
    }
}
