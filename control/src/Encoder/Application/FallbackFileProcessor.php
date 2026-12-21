<?php

declare(strict_types=1);

namespace App\Encoder\Application;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Wandelt eine hochgeladene Ersatzdatei in WAV (44,1 kHz, Stereo) und legt sie für den Encoder ab.
 * Liquidsoap liest das Verzeichnis des Senders regelmäßig neu ein; ein Neustart ist nicht nötig.
 */
final readonly class FallbackFileProcessor
{
    public const FILE_NAME = 'fallback.wav';

    /** Eine Sekunde WAV mit 44,1 kHz, 16 Bit, Stereo. Kürzere Dateien taugen nicht als Ersatz. */
    private const MIN_BYTES = 176_400;

    public function __construct(
        private PlatformConfig $platform,
        private SettingsRegistry $settings,
        private LoggerInterface $logger,
        private string $ffmpegBinary,
    ) {
    }

    public function process(Station $station, UploadedFile $file): void
    {
        if (!$file->isValid()) {
            throw new ApiException(422, 'fallback_upload_failed', sprintf('Die Datei kam nicht vollständig an (%s). Versuch es erneut; bei großen Dateien kann die Upload-Grenze des Servers zu klein sein.', $file->getErrorMessage()));
        }
        $maxMb = $this->settings->int('encoder.fallback_max_upload_mb');
        if ((int) $file->getSize() > $maxMb * 1024 * 1024) {
            throw new ApiException(413, 'fallback_too_large', sprintf('Die Datei ist %s MB groß, erlaubt sind höchstens %d MB (Einstellung „Größte Datei für das Ersatzprogramm“). Kürze sie oder speichere sie mit niedrigerer Bitrate.', number_format((int) $file->getSize() / 1048576, 1, ',', '.'), $maxMb));
        }

        $incoming = $this->platform->fallbackDir.'/.incoming';
        $target = $this->directory($station);
        foreach ([$incoming, $target] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0o755, true) && !is_dir($dir)) {
                throw new ApiException(500, 'fallback_storage_failed', 'Das Ersatzprogramm ließ sich nicht speichern, weil das Verzeichnis fehlt. Melde das dem Betrieb (FALLBACK_DIR prüfen).');
            }
        }
        $temporary = $incoming.'/'.$station->slug().'-'.bin2hex(random_bytes(6)).'.wav';

        $process = new Process([$this->ffmpegBinary, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-protocol_whitelist', 'file', '-format_whitelist', implode(',', $this->settings->list('encoder.fallback_formats')), '-i', $file->getPathname(), '-vn', '-ac', '2', '-ar', '44100', '-c:a', 'pcm_s16le', '-f', 'wav', $temporary]);
        $process->setTimeout($this->settings->int('encoder.fallback_convert_timeout_seconds'));
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            @unlink($temporary);
            throw new ApiException(422, 'fallback_timeout', 'Das Umwandeln der Datei hat zu lange gedauert. Lade eine kürzere Datei hoch oder erhöhe die Einstellung „Höchstdauer für das Umwandeln der Ersatzdatei“.');
        }
        if (!$process->isSuccessful() || !is_file($temporary) || (int) filesize($temporary) < self::MIN_BYTES) {
            $this->logger->warning('Ersatzprogramm für {station} ließ sich nicht umwandeln: {error}', ['station' => $station->slug(), 'error' => mb_substr($process->getErrorOutput(), 0, 500)]);
            @unlink($temporary);
            throw new ApiException(422, 'fallback_unreadable', 'Die Datei ließ sich nicht als Audio lesen oder ist kürzer als eine Sekunde. Lade eine Audiodatei in einem erlaubten Format hoch (Vorgabe: MP3, AAC, WAV, FLAC, OGG, M4A; Einstellung „Erlaubte Dateiformate für das Ersatzprogramm“).');
        }

        chmod($temporary, 0o644);
        if (!rename($temporary, $target.'/'.self::FILE_NAME)) {
            @unlink($temporary);
            throw new ApiException(500, 'fallback_storage_failed', 'Das Ersatzprogramm ließ sich nicht ablegen. Melde das dem Betrieb (Schreibrechte in FALLBACK_DIR prüfen).');
        }
    }

    public function remove(Station $station): void
    {
        $path = $this->directory($station).'/'.self::FILE_NAME;
        if (is_file($path)) {
            unlink($path);
        }
    }

    public function path(Station $station): string
    {
        return $this->directory($station).'/'.self::FILE_NAME;
    }

    private function directory(Station $station): string
    {
        return $this->platform->fallbackDir.'/'.$station->slug();
    }
}
