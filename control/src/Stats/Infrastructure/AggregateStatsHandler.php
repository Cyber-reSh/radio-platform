<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use App\Stats\Application\Aggregator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class AggregateStatsHandler
{
    public function __construct(private Aggregator $aggregator)
    {
    }

    public function __invoke(AggregateStatsMessage $message): int
    {
        $total = 0;
        // Weiter, bis keine Stunde mehr wartet; jeder Lauf ist eine eigene, kurze Transaktion.
        do {
            $done = $this->aggregator->run();
            $total += $done;
        } while ($done > 0);

        return $total;
    }
}
