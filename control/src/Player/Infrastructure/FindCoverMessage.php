<?php

declare(strict_types=1);

namespace App\Player\Infrastructure;

/** Sucht das Cover zu einem Titel, der gerade begonnen hat. Nach einer Störung folgt der nächste Versuch mit Verzögerung. */
final readonly class FindCoverMessage
{
    public function __construct(
        public string $artist,
        public string $title,
        public int $attempt = 1,
    ) {
    }
}
