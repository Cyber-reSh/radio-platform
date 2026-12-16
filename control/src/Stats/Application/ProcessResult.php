<?php

declare(strict_types=1);

namespace App\Stats\Application;

/** Ergebnis einer verarbeiteten Lieferung. */
final readonly class ProcessResult
{
    /** @param list<int> $connectionIds IDs der neuen Verbindungen */
    public function __construct(
        public int $inserted,
        public int $duplicates,
        public int $ignored,
        public int $excluded,
        public array $connectionIds,
    ) {
    }
}
