<?php

declare(strict_types=1);

namespace App\UsageReports\Application;

/** Eine Ausstrahlung eines Titels. Kurze Unterbrechungen durch einen Abriss der Zuspielung stecken darin, zählen aber nicht zur Spieldauer. */
final class Broadcast
{
    /** @param array<string, string> $delivered Angaben, die diese Ausstrahlung mitbrachte */
    public function __construct(
        public readonly LoggedTitle $title,
        public readonly int $start,
        public int $end,
        public int $playedSeconds,
        public bool $running,
        public array $delivered,
    ) {
    }
}
