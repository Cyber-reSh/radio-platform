<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Application\LoginLinks;
use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\AuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:login-link', description: 'Erzeugt einen einmaligen Link, der ein Konto direkt anmeldet')]
final class LoginLinkCommand extends Command
{
    private const TTL_SETTING = 'auth.login_link_ttl_minutes';

    public function __construct(
        private readonly LoginLinks $links,
        private readonly EntityManagerInterface $em,
        private readonly SettingsRegistry $settings,
        private readonly AuditRecorder $audit,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'E-Mail-Adresse des Kontos')
            ->addOption('minutes', null, InputOption::VALUE_REQUIRED, 'So viele Minuten gilt der Link; ohne Angabe gilt die Einstellung „Gültigkeit von Anmeldelinks“')
            ->addOption('unlock', null, InputOption::VALUE_NONE, 'Hebt die Sperre des Kontos auf, etwa wenn kein Betreiber mehr hineinkommt');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ttl = $this->settings->definition(self::TTL_SETTING);
        $given = $input->getOption('minutes');
        $minutes = $given === null ? $this->settings->int(self::TTL_SETTING) : filter_var($given, \FILTER_VALIDATE_INT, ['options' => ['min_range' => $ttl->min, 'max_range' => $ttl->max]]);
        if ($minutes === false) {
            $output->writeln(sprintf('--minutes braucht eine ganze Zahl zwischen %d und %d.', $ttl->min, $ttl->max));

            return Command::INVALID;
        }
        $email = mb_strtolower(trim((string) $input->getArgument('email')));
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($user === null) {
            $output->writeln(sprintf('Für „%s“ gibt es kein Konto. Prüfe die Schreibweise der E-Mail-Adresse.', $email));

            return Command::FAILURE;
        }
        if ($user->isLocked()) {
            if (!$input->getOption('unlock')) {
                $output->writeln(sprintf('Das Konto %s ist gesperrt, ein Link käme nicht hinein. Gib es in der Oberfläche unter „Konten“ frei oder ruf den Befehl mit --unlock auf.', $user->email()));

                return Command::FAILURE;
            }
            $user->unlock();
            $this->audit->record(null, 'account.unlocked', 'user', $user->id()->toRfc4122(), ['email' => $user->email()]);
        }
        $output->writeln($this->links->create($user, $minutes));
        $output->writeln('');
        $output->writeln(sprintf('Der Link meldet %s (%s) ohne Passwort an. Er gilt %d Minuten und nur ein Mal; gib ihn nur dieser Person.', $user->name(), $user->email(), $minutes));

        return Command::SUCCESS;
    }
}
