<?php

declare(strict_types=1);

namespace App\Alerts\Infrastructure;

/**
 * Wird mit Verzögerung verschickt, wenn der Encoder Stille meldet, und prüft dann, ob es noch still ist.
 */
final readonly class CheckSilenceMessage
{
    public function __construct(
        public string $stationId,
        public string $reportedAt,
    ) {
    }
}
