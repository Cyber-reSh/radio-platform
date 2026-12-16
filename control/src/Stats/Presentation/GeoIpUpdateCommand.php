<?php

declare(strict_types=1);

namespace App\Stats\Presentation;

use App\Stats\Infrastructure\GeoIpUpdateFailed;
use App\Stats\Infrastructure\GeoIpUpdater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:geoip:update', description: 'Lädt die GeoIP-Datenbanken (DB-IP Lite) des aktuellen Monats')]
final class GeoIpUpdateCommand extends Command
{
    public function __construct(private readonly GeoIpUpdater $updater)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Auch laden, wenn die Datei des Monats schon da ist');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            foreach ($this->updater->update((bool) $input->getOption('force')) as $file => $result) {
                $output->writeln(\sprintf('%s: %s.', $file, $result));
            }
        } catch (GeoIpUpdateFailed $e) {
            $output->writeln($e->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
