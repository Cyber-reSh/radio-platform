<?php

declare(strict_types=1);

namespace App\Player\Application;

/**
 * Die gebauten Dateien des Players (Vite-Build): player.js nach PLAYER_SCRIPT_PATH und das Stück mit hls.js nach
 * PLAYER_HLS_SCRIPT_PATH und das Skript der Seite mit dem Bild nach PLAYER_VIDEO_SCRIPT_PATH, dazu Version und Prüfwert
 * für Subresource Integrity.
 */
final readonly class PlayerScript
{
    public function __construct(private string $projectDir, private string $scriptPath, private string $hlsScriptPath, private string $videoScriptPath)
    {
    }

    public function version(): string
    {
        $file = $this->projectDir.'/VERSION';

        return is_file($file) ? trim((string) file_get_contents($file)) : 'dev';
    }

    public function contents(): ?string
    {
        return is_file($this->scriptPath) ? (string) file_get_contents($this->scriptPath) : null;
    }

    public function integrity(): ?string
    {
        return self::sri($this->contents());
    }

    /** Das Stück mit hls.js; null, wenn es im Abbild fehlt. */
    public function hlsContents(): ?string
    {
        return is_file($this->hlsScriptPath) ? (string) file_get_contents($this->hlsScriptPath) : null;
    }

    public function hlsIntegrity(): ?string
    {
        return self::sri($this->hlsContents());
    }

    /** Das Skript der Seite mit dem Bild eines Senders; null, wenn es im Abbild fehlt. */
    public function videoContents(): ?string
    {
        return is_file($this->videoScriptPath) ? (string) file_get_contents($this->videoScriptPath) : null;
    }

    private static function sri(?string $contents): ?string
    {
        return $contents === null ? null : 'sha384-'.base64_encode(hash('sha384', $contents, true));
    }
}
