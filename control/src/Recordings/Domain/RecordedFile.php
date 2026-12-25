<?php

declare(strict_types=1);

namespace App\Recordings\Domain;

/**
 * Eine Datei des Mitschnitts. Ihr Name ist der Beginn in Millisekunden seit 1970. Daneben liegt ein Verzeichnis
 * (.idx): je Sekunde acht Byte mit der Stelle, an der diese Sekunde in der Datei beginnt, immer auf einer Rahmengrenze.
 */
final class RecordedFile
{
    public const NAME_PATTERN = '~^(\d{13})\.(mp3|aac)$~';
    public const INDEX_ENTRY_BYTES = 8;
    public const CONTENT_TYPES = ['mp3' => 'audio/mpeg', 'aac' => 'audio/aac'];

    private ?int $endMs = null;

    public function __construct(
        public readonly string $path,
        public readonly string $name,
        public readonly int $startMs,
        public readonly string $codec,
        public readonly int $bytes,
    ) {
    }

    public static function indexPath(string $path): string
    {
        return substr($path, 0, -4).'.idx';
    }

    /** Ende des Tons. Die angefangene letzte Sekunde ergibt sich aus der mittleren Bitrate davor. */
    public function endMs(): int
    {
        return $this->endMs ??= $this->startMs + $this->durationMs();
    }

    /**
     * Stellen in der Datei für einen Zeitraum, auf ganze Sekunden nach außen gerundet.
     *
     * @return array{int, int} Beginn und Ende in Byte (Ende ausgeschlossen)
     */
    public function byteRange(int $fromMs, int $toMs): array
    {
        $entries = $this->entries();
        $from = $fromMs <= $this->startMs ? 0 : $this->entry(min($entries - 1, intdiv($fromMs - $this->startMs, 1000)));
        $until = intdiv(max(0, $toMs - $this->startMs) + 999, 1000);

        return [$from, $until >= $entries ? $this->bytes : max($from, $this->entry($until))];
    }

    public function read(int $from, int $length): string
    {
        return $length < 1 ? '' : (string) file_get_contents($this->path, false, null, $from, $length);
    }

    private function durationMs(): int
    {
        $entries = $this->entries();
        if ($entries < 2) {
            return $entries * 1000;
        }
        $last = $this->entry($entries - 1);
        $rate = $last / ($entries - 1);

        return ($entries - 1) * 1000 + ($rate > 0 ? (int) min(1000, ($this->bytes - $last) / $rate * 1000) : 0);
    }

    private function entries(): int
    {
        $index = self::indexPath($this->path);

        return is_file($index) ? intdiv((int) filesize($index), self::INDEX_ENTRY_BYTES) : 0;
    }

    private function entry(int $second): int
    {
        if ($second < 0) {
            return 0;
        }
        $raw = @file_get_contents(self::indexPath($this->path), false, null, $second * self::INDEX_ENTRY_BYTES, self::INDEX_ENTRY_BYTES);
        $value = $raw !== false && \strlen($raw) === self::INDEX_ENTRY_BYTES ? unpack('J', $raw) : false;

        return $value === false ? 0 : min($this->bytes, (int) $value[1]);
    }
}
