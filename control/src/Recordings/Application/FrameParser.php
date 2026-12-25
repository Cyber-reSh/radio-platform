<?php

declare(strict_types=1);

namespace App\Recordings\Application;

/**
 * Zerlegt einen MP3- oder AAC-Stream (ADTS) in seine Rahmen. Jeder Rahmen ist für sich abspielbar und hat eine feste
 * Dauer: Damit lässt sich der Ton ohne neues Kodieren an jeder Rahmengrenze schneiden, und die Länge ist bekannt.
 * Ein Rahmen gilt erst, wenn direkt dahinter der nächste beginnt; so fällt ein zufälliges Sync-Muster im Inhalt weg.
 */
final class FrameParser
{
    private const MP3_KBPS_V1 = [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320];
    private const MP3_KBPS_V2 = [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];
    /** Abtastraten je Kennung im Kopf des Rahmens: MPEG-1, MPEG-2, MPEG-2.5. */
    private const MP3_HZ = [3 => [44100, 48000, 32000], 2 => [22050, 24000, 16000], 0 => [11025, 12000, 8000]];
    private const AAC_HZ = [96000, 88200, 64000, 48000, 44100, 32000, 24000, 22050, 16000, 12000, 11025, 8000, 7350];
    private const AAC_SAMPLES = 1024;
    private const AAC_HEADER_BYTES = 7;

    private string $buffer = '';

    public function __construct(private readonly string $codec)
    {
        if (!\in_array($codec, ['mp3', 'aac'], true)) {
            throw new \InvalidArgumentException(\sprintf('Das Format „%s“ lässt sich nicht mitschneiden. Möglich sind mp3 und aac.', $codec));
        }
    }

    /**
     * Nimmt das nächste Stück des Streams und gibt alle Rahmen zurück, die damit vollständig sind.
     *
     * @return list<array{string, float}> Rahmen und seine Dauer in Sekunden
     */
    public function push(string $bytes): array
    {
        $this->buffer .= $bytes;
        $length = \strlen($this->buffer);
        $position = 0;
        $frames = [];
        while (true) {
            $sync = strpos($this->buffer, "\xFF", $position);
            if ($sync === false) {
                $position = $length;
                break;
            }
            $position = $sync;
            if ($length - $position < self::AAC_HEADER_BYTES) {
                break;
            }
            $frame = $this->header($position);
            if ($frame === null) {
                ++$position;
                continue;
            }
            [$size, $duration, $format] = $frame;
            if ($length - $position < $size + self::AAC_HEADER_BYTES) {
                break;
            }
            $next = $this->header($position + $size);
            if ($next === null || $next[2] !== $format) {
                ++$position;
                continue;
            }
            $frames[] = [substr($this->buffer, $position, $size), $duration];
            $position += $size;
        }
        $this->buffer = substr($this->buffer, $position);

        return $frames;
    }

    /** Bytes, die auf den Rest ihres Rahmens warten. */
    public function pending(): int
    {
        return \strlen($this->buffer);
    }

    /** @return array{int, float, string}|null Länge in Byte, Dauer in Sekunden, Kennung des Formats */
    private function header(int $at): ?array
    {
        if ($this->buffer[$at] !== "\xFF") {
            return null;
        }
        $second = \ord($this->buffer[$at + 1]);

        return $this->codec === 'mp3' ? $this->mp3Header($at, $second) : $this->aacHeader($at, $second);
    }

    /** @return array{int, float, string}|null */
    private function mp3Header(int $at, int $second): ?array
    {
        $version = ($second >> 3) & 3;
        $third = \ord($this->buffer[$at + 2]);
        $rate = self::MP3_HZ[$version][($third >> 2) & 3] ?? null;
        $kbps = ($version === 3 ? self::MP3_KBPS_V1 : self::MP3_KBPS_V2)[$third >> 4] ?? 0;
        // Elf Bits Sync, Layer III, gültige Abtastrate und Bitrate.
        if (($second & 0xE0) !== 0xE0 || (($second >> 1) & 3) !== 1 || $rate === null || $kbps === 0) {
            return null;
        }
        $samples = $version === 3 ? 1152 : 576;
        $size = intdiv(intdiv($samples, 8) * $kbps * 1000, $rate) + (($third >> 1) & 1);

        return [$size, $samples / $rate, $version.':'.$rate];
    }

    /** @return array{int, float, string}|null */
    private function aacHeader(int $at, int $second): ?array
    {
        $third = \ord($this->buffer[$at + 2]);
        $rate = self::AAC_HZ[($third >> 2) & 15] ?? null;
        $size = ((\ord($this->buffer[$at + 3]) & 3) << 11) | (\ord($this->buffer[$at + 4]) << 3) | (\ord($this->buffer[$at + 5]) >> 5);
        // Zwölf Bits Sync, Layer 0, gültige Abtastrate, Länge mindestens der Kopf.
        if (($second & 0xF6) !== 0xF0 || $rate === null || $size <= self::AAC_HEADER_BYTES) {
            return null;
        }
        $blocks = (\ord($this->buffer[$at + 6]) & 3) + 1;

        return [$size, $blocks * self::AAC_SAMPLES / $rate, (string) $rate];
    }
}
