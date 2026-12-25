<?php

declare(strict_types=1);

namespace App\Reports\Infrastructure;

use App\Reports\Application\ReportMailSender;
use App\Reports\Domain\ReportMail;
use App\Settings\Application\SettingsRegistry;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/** Die Sperre auf dem Eintrag gilt, bis das Ergebnis gespeichert ist: Ein doppelter Auftrag verschickt keine zweite Mail. */
#[AsMessageHandler]
final readonly class SendReportMailHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private ReportMailSender $sender,
        private SettingsRegistry $settings,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SendReportMailMessage $message): void
    {
        $this->em->wrapInTransaction(function () use ($message): void {
            $mail = $this->em->find(ReportMail::class, Uuid::fromString($message->mailId), LockMode::PESSIMISTIC_WRITE);
            if ($mail === null || $mail->sentAt() !== null || !$mail->recipient()->isSubscribed()) {
                return;
            }
            $context = ['station' => $mail->recipient()->station()->slug(), 'period' => $mail->period(), 'recipient' => $mail->recipient()->email()];
            if ($this->sender->send($mail)) {
                $mail->markSent($this->clock->now());
                $this->logger->info('Mediadaten {period} von {station} gingen an einen Empfänger raus.', ['station' => $context['station'], 'period' => $context['period']]);

                return;
            }
            $mail->markFailed();
            if ($mail->failures() > $this->settings->int('reports.mail_retries')) {
                $this->logger->error('Mediadaten {period} von {station} ließen sich nicht an {recipient} verschicken; weitere Versuche entfallen. Prüfe die Adresse und den Mailversand des Servers.', $context);
            }
        });
    }
}
