<?php

declare(strict_types=1);

namespace App\Encoder\Application;

use App\Settings\Application\SettingsRegistry;

/**
 * Die Qualitäten eines HLS-Streams aus der Einstellung `hls.audio_ladder`. Encoder und Verteiler lesen sie hier,
 * damit beide dieselben Namen verwenden: Aus `aac:96` wird die Qualität `aac-96`.
 */
final readonly class HlsLadder
{
    /** Einträge der Einstellung: he-aac mit 24 bis 64 kbit/s, aac mit 64 bis 320 kbit/s. */
    public const ITEM_PATTERN = '~^(?:he-aac:(?:2[4-9]|[3-5]\d|6[0-4])|aac:(?:6[4-9]|[7-9]\d|[12]\d\d|3[01]\d|320))$~';
    public const ITEM_HINT = 'Die Leiter kennt nur he-aac mit 24 bis 64 kbit/s und aac mit 64 bis 320 kbit/s, geschrieben wie aac:96.';

    /** Abtastrate der Segmente: der Takt, in dem der Encoder ohnehin rechnet. */
    public const SAMPLERATE = 44100;

    /** Kennung für Wiedergabelisten (RFC 6381) und Profil bei FDK-AAC je Codec der Einstellung. */
    private const CODECS = [
        'he-aac' => ['codec' => 'mp4a.40.5', 'aot' => 'mpeg4_he_aac'],
        'aac' => ['codec' => 'mp4a.40.2', 'aot' => 'mpeg4_aac_lc'],
    ];

    public function __construct(private SettingsRegistry $settings)
    {
    }

    /**
     * Die Qualitäten in der Reihenfolge der Einstellung; Player beginnen mit der ersten.
     *
     * @return list<array{variant: string, codec: string, bandwidth: int, kbps: int, aot: string}>
     */
    public function variants(): array
    {
        $variants = [];
        foreach ($this->settings->list('hls.audio_ladder') as $entry) {
            [$name, $kbps] = explode(':', $entry) + [1 => '0'];
            if (!isset(self::CODECS[$name])) {
                continue;
            }
            $variants[] = [
                'variant' => $name.'-'.(int) $kbps,
                'codec' => self::CODECS[$name]['codec'],
                'bandwidth' => (int) $kbps * 1000,
                'kbps' => (int) $kbps,
                'aot' => self::CODECS[$name]['aot'],
            ];
        }

        return $variants;
    }

    /** Encoder-Ausdruck von Liquidsoap für eine Qualität: ADTS, damit jedes Segment für sich abspielbar ist. */
    public static function encoder(int $kbps, string $aot): string
    {
        return sprintf('%%fdkaac(channels=2, samplerate=%d, bitrate=%d, aot="%s", afterburner=true, transmux="adts")', self::SAMPLERATE, $kbps, $aot);
    }
}
