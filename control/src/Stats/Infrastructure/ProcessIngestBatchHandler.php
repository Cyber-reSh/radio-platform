<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use App\Stats\Application\AccessLogProcessor;
use App\Stats\Application\ProcessResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class ProcessIngestBatchHandler
{
    public function __construct(private AccessLogProcessor $processor, private LoggerInterface $logger, private MessageBusInterface $bus)
    {
    }

    public function __invoke(ProcessIngestBatchMessage $message): ?ProcessResult
    {
        $result = $this->processor->process($message->batchId);
        if ($result !== null) {
            // Nur Zahlen: Zeilen und Adressen gehören nicht ins Log.
            $this->logger->info('Zugriffsprotokoll verarbeitet: {inserted} neu, {duplicates} doppelt, {ignored} übersprungen, {excluded} gefiltert.', [
                'inserted' => $result->inserted, 'duplicates' => $result->duplicates, 'ignored' => $result->ignored, 'excluded' => $result->excluded,
            ]);
            if ($result->connectionIds !== []) {
                $this->bus->dispatch(new AggregateStatsMessage());
            }
        }

        return $result;
    }
}
