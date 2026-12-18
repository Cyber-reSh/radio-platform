<?php

declare(strict_types=1);

namespace App\Player\Application;

/** Die gebaute Player-Datei (Vite-Build nach PLAYER_SCRIPT_PATH), ihre Version und ihr Prüfwert für Subresource Integrity. */
final readonly class PlayerScript
{
    public function __construct(private string $projectDir, private string $scriptPath)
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
        $contents = $this->contents();

        return $contents === null ? null : 'sha384-'.base64_encode(hash('sha384', $contents, true));
    }
}
