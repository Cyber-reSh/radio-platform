<?php

declare(strict_types=1);

namespace App\Stats\Presentation;

use App\Settings\Application\SettingsRegistry;
use App\Stats\Infrastructure\SessionPartitions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:stats:partitions', description: 'Legt die Monatsablage der Hörsitzungen im Voraus an')]
final class PartitionsCommand extends Command
{
    public function __construct(
        private readonly SessionPartitions $partitions,
        private readonly SettingsRegistry $settings,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ahead = $this->settings->int('stats.partitions_ahead_months');
        $created = $this->partitions->ensure($this->clock->now(), $ahead);
        if ($created === []) {
            $output->writeln(\sprintf('Die Ablage der Hörsitzungen reicht schon %d Monate voraus, nichts zu tun.', $ahead));
        } else {
            $output->writeln(\sprintf('Angelegt: %s.', implode(', ', $created)));
        }

        return Command::SUCCESS;
    }
}
