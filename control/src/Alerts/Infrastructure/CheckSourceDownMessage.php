<?php

declare(strict_types=1);

namespace App\Alerts\Infrastructure;

/**
 * Wird beim Trennen der Quelle mit Verzögerung verschickt und prüft dann, ob sie noch getrennt ist. Solange der Ausfall
 * dauert, verschickt die Prüfung sie für die Erinnerung erneut.
 */
final readonly class CheckSourceDownMessage
{
    public function __construct(
        public string $stationId,
        public string $disconnectedAt,
    ) {
    }
}
