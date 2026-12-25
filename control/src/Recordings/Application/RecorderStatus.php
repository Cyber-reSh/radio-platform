<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use App\Settings\Application\SettingsRegistry;

/**
 * Zustandsdatei des Dienstes „recorder“ im Volume des Mitschnitts. Der Dienst schreibt sie bei jedem Abgleich und bei jeder
 * Änderung; Oberfläche und Worker lesen sie.
 */
final readonly class RecorderStatus
{
    /** Bleiben so viele Abgleiche in Folge aus, gilt der Dienst als stehengeblieben. */
    private const MISSED_REFRESHES = 3;

    public function __construct(private string $file, private SettingsRegistry $settings)
    {
    }

    public function write(RecorderReport $report): void
    {
        $data = [
            'at' => $report->at->format(\DATE_ATOM),
            'paused' => $report->paused,
            'free_bytes' => $report->freeBytes,
            'stations' => (object) array_map(static fn (StationRecordingReport $s): array => [
                'state' => $s->state, 'stream' => $s->stream, 'mount' => $s->mount, 'since' => $s->since->format(\DATE_ATOM), 'message' => $s->message,
            ], $report->stations),
        ];
        // Erst fertig schreiben, dann umbenennen: Wer liest, sieht nie eine halbe Datei. Ohne Platz bleibt der alte Stand.
        $temporary = $this->file.'.new';
        $json = json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($temporary, $json) === \strlen($json)) {
            @rename($temporary, $this->file);
        }
    }

    public function read(): ?RecorderReport
    {
        $data = is_file($this->file) ? json_decode((string) @file_get_contents($this->file), true) : null;
        $at = \is_array($data) ? self::time($data['at'] ?? null) : null;
        if (!\is_array($data) || $at === null) {
            return null;
        }
        $stations = [];
        foreach (\is_array($data['stations'] ?? null) ? $data['stations'] : [] as $id => $station) {
            $since = \is_array($station) ? self::time($station['since'] ?? null) : null;
            if (\is_array($station) && $since !== null) {
                $stations[(string) $id] = new StationRecordingReport(
                    (string) ($station['state'] ?? StationRecordingReport::WAITING), (string) ($station['stream'] ?? ''), (string) ($station['mount'] ?? ''), $since,
                    \is_string($station['message'] ?? null) ? $station['message'] : null,
                );
            }
        }

        return new RecorderReport($at, ($data['paused'] ?? false) === true, \is_int($data['free_bytes'] ?? null) ? $data['free_bytes'] : null, $stations);
    }

    /** Meldet sich der Dienst noch? */
    public function isFresh(RecorderReport $report, \DateTimeImmutable $now): bool
    {
        return $now->getTimestamp() - $report->at->getTimestamp() <= self::MISSED_REFRESHES * $this->settings->int('recording.refresh_seconds');
    }

    /**
     * Streams, die der Mitschnitt gerade selbst abruft. Icecast zählt ihn dort als Hörer, die Plattform zieht ihn ab.
     *
     * @return list<string>
     */
    public function ownMounts(\DateTimeImmutable $now): array
    {
        $report = $this->read();
        if ($report === null || !$this->isFresh($report, $now)) {
            return [];
        }

        return array_values(array_map(static fn (StationRecordingReport $s): string => $s->mount,
            array_filter($report->stations, static fn (StationRecordingReport $s): bool => $s->state === StationRecordingReport::RECORDING)));
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        $time = \is_string($value) ? \DateTimeImmutable::createFromFormat(\DATE_ATOM, $value) : false;

        return $time === false ? null : $time;
    }
}
