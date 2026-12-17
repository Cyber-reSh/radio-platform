<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use App\Settings\Application\SettingsRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class EnsurePartitionsHandler
{
    public function __construct(
        private SessionPartitions $partitions,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** @return list<string> neu angelegte Partitionen */
    public function __invoke(EnsurePartitionsMessage $message): array
    {
        $created = $this->partitions->ensure($this->clock->now(), $this->settings->int('stats.partitions_ahead_months'));
        if ($created !== []) {
            $this->logger->info('Ablage der Hörsitzungen angelegt: {names}.', ['names' => implode(', ', $created)]);
        }

        return $created;
    }
}
