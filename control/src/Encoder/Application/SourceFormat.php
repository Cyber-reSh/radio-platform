<?php

declare(strict_types=1);

namespace App\Encoder\Application;

/**
 * Format, das ein Sendeprogramm beim Verbinden ankündigt (Kopfzeilen von Icecast- und Shoutcast-Quellen).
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

    private function __construct(public ?string $codec, public ?int $bitrate)
    {
    }

    /** @param array<string, string> $headers Schlüssel in Kleinbuchstaben */
    public static function fromHeaders(array $headers): ?self
    {
        $type = strtolower(trim(explode(';', $headers['content-type'] ?? '')[0]));
        $codec = self::CODECS_BY_TYPE[$type] ?? null;

        $bitrate = null;
        foreach (['ice-bitrate', 'icy-br'] as $name) {
            if (isset($headers[$name]) && ctype_digit(trim($headers[$name]))) {
                $bitrate = (int) trim($headers[$name]);
                break;
            }
        }
        if ($bitrate === null && isset($headers['ice-audio-info'])) {
            parse_str(str_replace(';', '&', $headers['ice-audio-info']), $info);
            foreach (['ice-bitrate', 'bitrate', 'ice_bitrate'] as $name) {
                if (isset($info[$name]) && \is_string($info[$name]) && ctype_digit($info[$name])) {
                    $bitrate = (int) $info[$name];
                    break;
                }
            }
        }
        if ($codec === null && $bitrate === null) {
            return null;
        }

        return new self($codec, $bitrate !== null && $bitrate > 0 ? $bitrate : null);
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
            default => 'unbekanntes Format',
        };

        return $this->bitrate !== null ? sprintf('%s, %d kbps', $codec, $this->bitrate) : $codec;
    }
}
