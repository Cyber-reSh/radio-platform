<?php

declare(strict_types=1);

namespace App\Programme\Application;

/** Ein Termin einer Sendung. */
final readonly class ShowOccurrence
{
    public function __construct(
        public string $showId,
        public string $name,
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public ?string $description = null,
    ) {
    }
}
