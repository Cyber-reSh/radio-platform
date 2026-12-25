<?php

declare(strict_types=1);

namespace App\Recordings\Presentation;

use App\Recordings\Application\Recorder;
use App\Recordings\Application\RecordingStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Dienst „recorder“. Er endet mit dem Container; ein Neustart setzt an der letzten Datei an. */
#[AsCommand(name: 'app:recorder', description: 'Schneidet das Programm der Sender mit, die den Mitschnitt eingeschaltet haben')]
final class RecorderCommand extends Command
{
    public function __construct(private readonly Recorder $recorder, private readonly RecordingStore $store)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $directory = $this->store->directory();
        if ((!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) || !is_writable($directory)) {
            $output->writeln(\sprintf('Der Mitschnitt kann nicht in den Ordner %s schreiben. Prüfe RECORDINGS_DIR und ob der Ordner dem Benutzer des Dienstes gehört.', $directory));

            return Command::FAILURE;
        }
        $output->writeln('Der Mitschnitt ist gestartet.');
        $this->recorder->run();
    }
}
