<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

/** Verarbeite eine angelieferte Lieferung des Zugriffsprotokolls zu Verbindungen. */
final readonly class ProcessIngestBatchMessage
{
    public function __construct(public string $batchId)
    {
    }
}
