<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use App\Recordings\Domain\RecordedFile;

/** Schreibt eine Datei des Mitschnitts samt Verzeichnis der Sekunden. */
final class RecordingWriter
{
    private const ADVICE = 'Prüfe Platz und Rechte im Volume „recordings“.';

    /** @var resource */
    private $audio;
    /** @var resource */
    private $index;
    private int $bytes = 0;
    private int $entries = 0;
    private float $lengthMs = 0.0;
    private string $audioBuffer = '';
    private string $indexBuffer = '';

    public function __construct(public readonly string $path, public readonly int $startMs)
    {
        $directory = \dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0o750, true) && !is_dir($directory)) {
            throw new RecordingFailed(\sprintf('Der Ordner für den Mitschnitt lässt sich nicht anlegen (%s). %s', self::reason(), self::ADVICE));
        }
        $audio = @fopen($path, 'xb');
        $index = $audio === false ? false : @fopen(RecordedFile::indexPath($path), 'wb');
        if ($audio === false || $index === false) {
            throw new RecordingFailed(\sprintf('Eine neue Datei des Mitschnitts lässt sich nicht anlegen (%s). %s', self::reason(), self::ADVICE));
        }
        $this->audio = $audio;
        $this->index = $index;
    }

    public function append(string $frame, float $durationMs): void
    {
        while ($this->entries * 1000 <= $this->lengthMs) {
            $this->indexBuffer .= pack('J', $this->bytes);
            ++$this->entries;
        }
        $this->audioBuffer .= $frame;
        $this->bytes += \strlen($frame);
        $this->lengthMs += $durationMs;
    }

    /** Erst der Ton, dann das Verzeichnis: Es zeigt nie auf eine Stelle, die in der Datei noch fehlt. */
    public function flush(): void
    {
        $this->write($this->audio, $this->audioBuffer);
        $this->write($this->index, $this->indexBuffer);
        $this->audioBuffer = $this->indexBuffer = '';
    }

    public function endMs(): int
    {
        return $this->startMs + (int) $this->lengthMs;
    }

    public function close(): void
    {
        if (\is_resource($this->audio)) {
            fclose($this->audio);
        }
        if (\is_resource($this->index)) {
            fclose($this->index);
        }
    }

    /** @param resource $file */
    private function write($file, string $data): void
    {
        if ($data !== '' && @fwrite($file, $data) !== \strlen($data)) {
            throw new RecordingFailed(\sprintf('Der Mitschnitt lässt sich nicht schreiben (%s). %s', self::reason(), self::ADVICE));
        }
    }

    private static function reason(): string
    {
        $message = error_get_last()['message'] ?? 'ohne Angabe des Systems';

        // Hinter dem letzten Doppelpunkt steht der Grund des Systems, davor der Pfad auf dem Server.
        return trim(substr($message, (int) strrpos($message, ':')), ': ');
    }
}
