<?php

declare(strict_types=1);

namespace App\Tests\Recordings;

/** Künstlicher Ton für die Tests des Mitschnitts: gültige Rahmen mit erkennbarem Inhalt, ohne echtes Kodieren. */
final class AudioFixture
{
    /** MP3 mit 48 kHz und 128 kbit/s: jeder Rahmen hat 384 Byte und dauert 24 ms. */
    public const MP3_FRAME_BYTES = 384;
    public const MP3_FRAME_MS = 24;

    /** @param int $from laufende Nummer des ersten Rahmens; sie steht lesbar im Rahmen */
    public static function mp3(int $frames, int $from = 0): string
    {
        $data = '';
        for ($i = $from; $i < $from + $frames; ++$i) {
            $data .= "\xFF\xFB\x94\x00".str_pad(sprintf('#%08d', $i), self::MP3_FRAME_BYTES - 4, '.');
        }

        return $data;
    }

    /** ADTS mit 48 kHz: jeder Rahmen hat 1024 Abtastwerte. */
    public static function aac(int $frames, int $payload = 200): string
    {
        $length = 7 + $payload;
        $header = pack('C7', 0xFF, 0xF1, 0x4C, 0x80 | ($length >> 11), ($length >> 3) & 0xFF, (($length & 7) << 5) | 0x1F, 0xFC);

        return str_repeat($header.str_repeat('a', $payload), $frames);
    }

    /** Nummer des ersten vollständigen Rahmens in einem Stück MP3. */
    public static function firstNumber(string $data): int
    {
        return preg_match('~#(\d{8})~', $data, $match) ? (int) $match[1] : -1;
    }

    public static function lastNumber(string $data): int
    {
        return preg_match_all('~#(\d{8})~', $data, $match) ? (int) end($match[1]) : -1;
    }
}
