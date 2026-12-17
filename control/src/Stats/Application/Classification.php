<?php

declare(strict_types=1);

namespace App\Stats\Application;

final readonly class Classification
{
    public function __construct(
        public string $channel,
        public ?string $player,
        public ?string $device,
        /** Grund, warum der Abruf nicht zählt (Classifier::EXCLUDED_*), sonst null. */
        public ?string $excludedReason,
    ) {
    }
}
