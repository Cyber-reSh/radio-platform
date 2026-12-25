<?php

declare(strict_types=1);

namespace App\Video\Application;

use App\Delivery\Application\HlsDelivery;
use App\Shared\Application\PlatformConfig;
use App\Video\Domain\VideoChannel;

/**
 * Die Annahme von Video aus Sicht von control: ob sie auf dieser Plattform läuft und unter welchen Adressen ein Sender
 * sein Bild per RTMP oder SRT schickt.
 */
final readonly class VideoIngest
{
    /** Pfad der Hauptliste auf der Hörer-Adresse, wie der Verteiler ihn beantwortet. */
    public const MASTER_PATH = 'video/live.m3u8';
    /** Seite mit dem Bild des Senders zum Aufrufen und Einbetten, auf der Hörer-Adresse. */
    public const PAGE_PATH = 'player/video';
    /** Platzhalter in den Adressen, solange der Schlüssel nicht gezeigt wird. */
    public const KEY_PLACEHOLDER = '<Schlüssel>';
    /** Name vor dem Schlüssel in der SRT-Adresse. SRT verlangt dort einen Namen; geprüft wird nur der Schlüssel. */
    private const SRT_USER = 'key';

    private bool $enabled;
    private int $rtmpPort;
    private int $srtPort;

    public function __construct(
        private PlatformConfig $platform,
        private HlsDelivery $hls,
        string $enabled,
        private string $token,
        string $rtmpPort,
        string $srtPort,
    ) {
        if (!\in_array($enabled, ['0', '1'], true)) {
            throw new \InvalidArgumentException(sprintf('VIDEO_ENABLED muss 0 (keine Annahme von Video) oder 1 sein, ist aber „%s“.', $enabled));
        }
        $this->enabled = $enabled === '1';
        $this->rtmpPort = self::port($rtmpPort, 'VIDEO_RTMP_PORT');
        $this->srtPort = self::port($srtPort, 'VIDEO_SRT_PORT');
    }

    public function available(): bool
    {
        return $this->unavailableReason() === null;
    }

    /** Was dem Betreiber fehlt, damit Sender Video einschalten können; null, wenn alles da ist. */
    public function unavailableReason(): ?string
    {
        if (!$this->enabled) {
            return 'Video ist auf dieser Plattform ausgeschaltet. Der Betreiber setzt VIDEO_ENABLED=1 in der .env und rollt die Plattform neu aus.';
        }
        if (\strlen(trim($this->token)) < 16) {
            return 'Die Annahme von Video kann sich nicht bei der Steuerung anmelden: INTERNAL_TOKEN_VIDEO fehlt. Der Betreiber rollt die Plattform neu aus (deploy.sh erzeugt das Token in der .env).';
        }
        if (!$this->hls->available()) {
            return 'Video wird wie HLS mit signierten Links ausgeliefert, und der Schlüssel dafür fehlt. Der Betreiber rollt die Plattform neu aus (deploy.sh erzeugt HLS_SIGNING_KEY in der .env).';
        }

        return null;
    }

    /**
     * Adressen für das Sendeprogramm. OBS und ähnliche Programme fragen Server und Streamschlüssel getrennt ab.
     *
     * @return array{rtmp: array{url: string, server: string, stream_key: string}, srt: array{url: string}}
     */
    public function addresses(string $slug, ?string $key): array
    {
        $key ??= self::KEY_PLACEHOLDER;
        $server = sprintf('rtmp://%s:%d/%s', $this->platform->ingestHost, $this->rtmpPort, VideoChannel::PATH_PREFIX);
        $streamKey = sprintf('%s?token=%s', $slug, $key);

        return [
            'rtmp' => ['url' => $server.'/'.$streamKey, 'server' => $server, 'stream_key' => $streamKey],
            'srt' => ['url' => sprintf('srt://%s:%d?streamid=publish:%s:%s:%s', $this->platform->ingestHost, $this->srtPort, VideoChannel::pathFor($slug), self::SRT_USER, $key)],
        ];
    }

    /** Adresse der Hauptliste für Zuschauer. */
    public function watchUrl(string $slug): string
    {
        return $this->platform->outStreamUrl($slug, self::MASTER_PATH);
    }

    /** Adresse der Seite mit dem Bild. */
    public function pageUrl(string $slug): string
    {
        return $this->platform->outStreamUrl($slug, self::PAGE_PATH);
    }

    private static function port(string $value, string $name): int
    {
        if (preg_match('/^\d{1,5}$/', $value) !== 1 || (int) $value < 1 || (int) $value > 65535) {
            throw new \InvalidArgumentException(sprintf('%s muss ein Port von 1 bis 65535 sein, ist aber „%s“.', $name, $value));
        }

        return (int) $value;
    }
}
