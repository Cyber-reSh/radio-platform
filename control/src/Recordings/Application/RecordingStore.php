<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use App\Recordings\Domain\RecordedFile;
use App\Recordings\Domain\RecordingUsage;

/**
 * Ablage des Mitschnitts: `<Sender-ID>/<Tag in UTC>/<Beginn in Millisekunden>.<mp3|aac>`. Schreiben und Löschen macht nur
 * der Dienst „recorder“; die Oberfläche liest. Gelöscht wird nur, was nach diesem Muster heißt.
 */
final readonly class RecordingStore
{
    private const STATION_PATTERN = '~^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$~';
    private const DAY_PATTERN = '~^\d{4}-\d{2}-\d{2}$~';
    private const DAY_MS = 86400000;

    public function __construct(private string $directory)
    {
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function create(string $stationId, string $codec, int $startMs): RecordingWriter
    {
        while (is_file($path = $this->path($stationId, $startMs, $codec))) {
            ++$startMs;
        }

        return new RecordingWriter($path, $startMs);
    }

    /** @return list<string> Sender, von denen Dateien da sind */
    public function stationIds(): array
    {
        return $this->entries($this->directory, self::STATION_PATTERN);
    }

    /**
     * Dateien, in denen Ton aus diesem Zeitraum liegt, die älteste zuerst.
     *
     * @return list<RecordedFile>
     */
    public function files(string $stationId, int $fromMs, int $toMs): array
    {
        $files = [];
        // Eine Datei liegt im Ordner ihres Beginns und kann in den nächsten Tag reichen.
        $first = gmdate('Y-m-d', intdiv(max(0, $fromMs - self::DAY_MS), 1000));
        $last = gmdate('Y-m-d', intdiv(max(0, $toMs), 1000));
        foreach ($this->dayFolders($stationId) as $day) {
            if ($day < $first || $day > $last) {
                continue;
            }
            foreach ($this->filesOfDay($stationId, $day) as $file) {
                if ($file->startMs < $toMs && $file->endMs() > $fromMs) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    public function find(string $stationId, string $name): ?RecordedFile
    {
        if (!preg_match(self::STATION_PATTERN, $stationId) || !preg_match(RecordedFile::NAME_PATTERN, $name, $match)) {
            return null;
        }

        return $this->file($this->path($stationId, (int) $match[1], $match[2]));
    }

    /** Ende der jüngsten Datei; null ohne Mitschnitt. */
    public function lastEndMs(string $stationId): ?int
    {
        foreach (array_reverse($this->dayFolders($stationId)) as $day) {
            $files = $this->filesOfDay($stationId, $day);
            if ($files !== []) {
                return end($files)->endMs();
            }
        }

        return null;
    }

    /** @return list<string> Tage mit Mitschnitt in der angegebenen Zeitzone, der älteste zuerst */
    public function days(string $stationId, \DateTimeZone $zone): array
    {
        $days = [];
        foreach ($this->dayFolders($stationId) as $folder) {
            $files = $this->filesOfDay($stationId, $folder);
            foreach ($files === [] ? [] : [$files[0]->startMs, end($files)->startMs, end($files)->endMs() - 1] as $time) {
                $days[(new \DateTimeImmutable('@'.intdiv($time, 1000)))->setTimezone($zone)->format('Y-m-d')] = true;
            }
        }
        ksort($days);

        return array_map('strval', array_keys($days));
    }

    public function usage(string $stationId): RecordingUsage
    {
        $bytes = 0;
        $oldest = null;
        foreach ($this->dayFolders($stationId) as $day) {
            foreach ($this->filesOfDay($stationId, $day) as $file) {
                $bytes += $this->size($file);
                $oldest ??= $file->startMs;
            }
        }

        return new RecordingUsage($bytes, $oldest);
    }

    /**
     * Entfernt Dateien, deren Ton bis $beforeMs endete, und danach die ältesten, bis der Sender unter $maxBytes liegt. Mit
     * $keepNewest bleibt die jüngste Datei in jedem Fall, weil sie gerade geschrieben wird.
     *
     * @return int Anzahl der entfernten Dateien
     */
    public function prune(string $stationId, int $beforeMs, ?int $maxBytes, bool $keepNewest): int
    {
        $files = [];
        foreach ($this->dayFolders($stationId) as $day) {
            array_push($files, ...$this->filesOfDay($stationId, $day));
        }
        if ($keepNewest) {
            array_pop($files);
        }
        $total = $maxBytes === null ? 0 : $this->usage($stationId)->bytes;
        $removed = 0;
        foreach ($files as $file) {
            $tooMuch = $maxBytes !== null && $total > $maxBytes;
            if (!$tooMuch && $file->endMs() > $beforeMs) {
                break;
            }
            $total -= $this->size($file);
            $this->remove($file);
            ++$removed;
        }

        return $removed;
    }

    /** Freier Platz in Byte; null, wenn das System keine Angabe macht. */
    public function freeBytes(): ?int
    {
        $free = @disk_free_space($this->directory);

        return $free === false ? null : (int) $free;
    }

    public function totalBytes(): ?int
    {
        $total = @disk_total_space($this->directory);

        return $total === false ? null : (int) $total;
    }

    private function size(RecordedFile $file): int
    {
        $index = RecordedFile::indexPath($file->path);

        return $file->bytes + (is_file($index) ? (int) filesize($index) : 0);
    }

    private function remove(RecordedFile $file): void
    {
        @unlink(RecordedFile::indexPath($file->path));
        @unlink($file->path);
        // Gelingt nur bei leerem Ordner.
        @rmdir(\dirname($file->path));
    }

    /** @return list<string> */
    private function dayFolders(string $stationId): array
    {
        return preg_match(self::STATION_PATTERN, $stationId) ? $this->entries($this->directory.'/'.$stationId, self::DAY_PATTERN) : [];
    }

    /** @return list<RecordedFile> */
    private function filesOfDay(string $stationId, string $day): array
    {
        $folder = $this->directory.'/'.$stationId.'/'.$day;

        return array_values(array_filter(array_map(fn (string $name): ?RecordedFile => $this->file($folder.'/'.$name), $this->entries($folder, RecordedFile::NAME_PATTERN))));
    }

    private function file(string $path): ?RecordedFile
    {
        clearstatcache(true, $path);
        $bytes = is_file($path) ? filesize($path) : false;
        if ($bytes === false || !preg_match(RecordedFile::NAME_PATTERN, basename($path), $match)) {
            return null;
        }
        clearstatcache(true, RecordedFile::indexPath($path));

        return new RecordedFile($path, $match[0], (int) $match[1], $match[2], $bytes);
    }

    private function path(string $stationId, int $startMs, string $codec): string
    {
        return $this->directory.'/'.$stationId.'/'.gmdate('Y-m-d', intdiv($startMs, 1000)).'/'.$startMs.'.'.$codec;
    }

    /** @return list<string> Namen in einem Ordner, die zum Muster passen, aufsteigend; leer, wenn es ihn nicht gibt */
    private function entries(string $folder, string $pattern): array
    {
        $names = is_dir($folder) ? @scandir($folder) : [];

        return array_values(array_filter($names === false ? [] : $names, static fn (string $name): bool => preg_match($pattern, $name) === 1));
    }
}
