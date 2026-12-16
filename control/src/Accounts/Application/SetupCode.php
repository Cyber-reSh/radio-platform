<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use Psr\Log\LoggerInterface;

/**
 * Einrichtungscode für die Ersteinrichtung. Nur der Betreiber sieht ihn: über bin/console app:setup-code oder das Serverlog.
 */
final readonly class SetupCode
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private string $path;

    public function __construct(string $path, string $projectDir, private LoggerInterface $logger)
    {
        $this->path = str_starts_with($path, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $path) ? $path : $projectDir.'/'.$path;
    }

    public function current(): string
    {
        if (is_file($this->path)) {
            $code = trim((string) file_get_contents($this->path));
            if ($code !== '') {
                return $code;
            }
        }

        $code = '';
        for ($i = 0; $i < 24; ++$i) {
            $code .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
        }
        $dir = \dirname($this->path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Der Ordner für den Einrichtungscode lässt sich nicht anlegen: %s. Prüfe SETUP_CODE_PATH und die Rechte.', $dir));
        }
        file_put_contents($this->path, $code."\n");
        @chmod($this->path, 0600);
        $this->logger->warning('Einrichtungscode für die Ersteinrichtung: {code}. Abrufbar mit bin/console app:setup-code.', ['code' => $code]);

        return $code;
    }

    public function matches(string $given): bool
    {
        return hash_equals($this->current(), strtoupper(trim($given)));
    }

    public function consume(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }
}
