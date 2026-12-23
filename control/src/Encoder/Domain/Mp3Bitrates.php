<?php

declare(strict_types=1);

namespace App\Encoder\Domain;

/**
 * Bitraten, die MP3 kennt. Anders als AAC gibt es nur feste Stufen, und welche, hängt an der Abtastrate: ab 32 kHz gilt
 * MPEG-1, darunter MPEG-2. Bei jedem anderen Wert beendet sich Liquidsoap beim Start mit „invalid bitrate value“, samt
 * allen Streams des Senders; „liquidsoap --check“ bemerkt das vorher nicht.
 */
final class Mp3Bitrates
{
    private const MPEG1 = [32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320];
    private const MPEG2 = [16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];
    private const MPEG1_FROM_HZ = 32000;

    /** @return list<int> */
    public static function forSamplerate(int $samplerate): array
    {
        return $samplerate >= self::MPEG1_FROM_HZ ? self::MPEG1 : self::MPEG2;
    }
}
