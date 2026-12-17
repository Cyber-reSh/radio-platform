<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use App\Stats\Application\PeriodCloser;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ClosePeriodsHandler
{
    public function __construct(private PeriodCloser $closer, private LoggerInterface $logger)
    {
    }

    public function __invoke(ClosePeriodsMessage $message): int
    {
        $created = $this->closer->closeDue();
        foreach ($created as $version) {
            $this->logger->info('Statistik: Monat {period} für {station} abgeschlossen (Fassung {version}).', [
                'period' => $version->period(), 'station' => $version->station()->slug(), 'version' => $version->version(),
            ]);
        }

        return \count($created);
    }
}
