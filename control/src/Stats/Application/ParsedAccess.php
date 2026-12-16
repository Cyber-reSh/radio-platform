<?php

declare(strict_types=1);

namespace App\Stats\Application;

/**
 * Ein Hörer-Abruf aus einer Zeile des Zugriffsprotokolls. Die IP-Adresse lebt nur in diesem Objekt, solange die Zeile
 * verarbeitet wird, und wird nie gespeichert oder protokolliert.
 */
final readonly class ParsedAccess
{
    /** @param array<string, string> $query Parameter der Adresse */
    public function __construct(
        public string $ip,
        public \DateTimeImmutable $startedAt,
        public \DateTimeImmutable $endedAt,
        public string $host,
        public ?int $port,
        public string $path,
        public array $query,
        public int $status,
        public int $bytes,
        public ?string $userAgent,
        public ?string $referer,
    ) {
    }

    public function durationSeconds(): float
    {
        return ($this->endedAt->format('U.u') - $this->startedAt->format('U.u'));
    }
}
