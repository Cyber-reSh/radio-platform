<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use App\Stats\Application\IngestBatches;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/** Merkt eine Lieferung als gescheitert, sobald keine Wiederholung mehr folgt. */
#[AsEventListener]
final readonly class MarkFailedBatch
{
    public function __construct(private IngestBatches $batches)
    {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if ($message instanceof ProcessIngestBatchMessage && !$event->willRetry()) {
            $this->batches->markFailed($message->batchId);
        }
    }
}
