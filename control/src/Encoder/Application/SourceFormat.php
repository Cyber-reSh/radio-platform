<?php

declare(strict_types=1);

namespace App\Encoder\Application;

/**
 * Format, das eine Quelle beim Verbinden ankündigt (Kopfzeilen von Icecast- und Shoutcast-Quellen, zugespielt oder
 * abgeholt).
 */
final readonly class SourceFormat
{
    private const CODECS_BY_TYPE = [
        'audio/mpeg' => 'mp3',
        'audio/mp3' => 'mp3',
        'audio/aac' => 'aac',
        'audio/aacp' => 'aac',
        'audio/x-aac' => 'aac',
        'audio/mp4' => 'aac',
        'audio/ogg' => 'other',
        'application/ogg' => 'other',
        'audio/flac' => 'other',
    ];

    /** Kopfzeilen mit der Bitrate in kbps, in der Reihenfolge ihres Vorrangs. */
    private const BITRATE_HEADERS = ['ice-bitrate', 'icy-br'];

    /** Das Audio-Info-Feld: Zugespielte Quellen senden es als ice-audio-info, bei abgeholten reicht Liquidsoap es als icy-audio-info durch. */
    private const AUDIO_INFO_HEADERS = ['ice-audio-info', 'icy-audio-info'];

    /** Schlüssel der Bitrate im Audio-Info-Feld. */
    private const AUDIO_INFO_KEYS = ['ice-bitrate', 'bitrate', 'ice_bitrate'];

    private function __construct(public ?string $codec, public ?int $bitrate)
    {
    }

    /** @param array<string, string> $headers Schlüssel in Kleinbuchstaben */
    public static function fromHeaders(array $headers): ?self
    {
        $type = strtolower(trim(explode(';', $headers['content-type'] ?? '')[0]));
        $codec = self::CODECS_BY_TYPE[$type] ?? null;

        $bitrate = self::firstBitrate($headers, self::BITRATE_HEADERS);
        foreach (self::AUDIO_INFO_HEADERS as $header) {
            if ($bitrate === null && isset($headers[$header])) {
                parse_str(str_replace(';', '&', $headers[$header]), $info);
                $bitrate = self::firstBitrate($info, self::AUDIO_INFO_KEYS);
            }
        }
        if ($codec === null && $bitrate === null) {
            return null;
        }

        return new self($codec, $bitrate);
    }

    /**
     * Erste brauchbare Bitrate unter den genannten Schlüsseln. Eine 0 zählt als „keine Angabe“: Manche Server senden
     * icy-br: 0 und nennen die Bitrate nur im Audio-Info-Feld.
     *
     * @param array<array-key, mixed> $values
     * @param list<string>            $names
     */
    private static function firstBitrate(array $values, array $names): ?int
    {
        foreach ($names as $name) {
            $value = $values[$name] ?? null;
            if (\is_string($value) && ctype_digit(trim($value)) && (int) trim($value) > 0) {
                return (int) trim($value);
            }
        }

        return null;
    }

    /** Weicht das Format vom eingetragenen ab? Unbekannte Teile zählen nicht als Abweichung. */
    public function differsFrom(string $declaredCodec, ?int $declaredBitrate): bool
    {
        if ($this->codec !== null && $declaredCodec !== 'other' && $this->codec !== $declaredCodec) {
            return true;
        }

        return $this->bitrate !== null && $declaredBitrate !== null && $this->bitrate !== $declaredBitrate;
    }

    public function label(): string
    {
        $codec = match ($this->codec) {
            'mp3' => 'MP3',
            'aac' => 'AAC',
            'other' => 'anderes Format',
            default => null,
        };
        $bitrate = $this->bitrate !== null ? sprintf('%d kbps', $this->bitrate) : null;

        // Mindestens eines von beiden ist bekannt, sonst gäbe es dieses Objekt nicht.
        return implode(', ', array_filter([$codec, $bitrate], static fn (?string $part): bool => $part !== null));
    }
}
