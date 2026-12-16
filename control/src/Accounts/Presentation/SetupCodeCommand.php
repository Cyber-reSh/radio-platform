<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Application\OperatorExists;
use App\Accounts\Application\SetupCode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:setup-code', description: 'Zeigt den Einrichtungscode für die Ersteinrichtung')]
final class SetupCodeCommand extends Command
{
    public function __construct(private readonly SetupCode $setupCode, private readonly OperatorExists $operatorExists)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->operatorExists->check()) {
            $output->writeln('Die Ersteinrichtung ist abgeschlossen, es gibt schon einen Administrator. Ein Einrichtungscode wird nicht mehr gebraucht.');

            return Command::FAILURE;
        }
        $output->writeln($this->setupCode->current());

        return Command::SUCCESS;
    }
}
