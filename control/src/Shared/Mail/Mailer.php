<?php

declare(strict_types=1);

namespace App\Shared\Mail;

use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;

/**
 * Verschickt Text-Mails aus templates/mail/. Scheitert der Versand, steht der Grund im Log und der Aufrufer bekommt false.
 */
final readonly class Mailer
{
    public function __construct(private MailerInterface $mailer, private LoggerInterface $logger)
    {
    }

    /**
     * @param list<string>|string  $to
     * @param array<string, mixed> $context
     */
    public function send(array|string $to, string $subject, string $template, array $context): bool
    {
        $email = (new TemplatedEmail())
            ->to(...(array) $to)
            ->subject($subject)
            ->textTemplate('mail/'.$template.'.txt.twig')
            ->context($context);
        try {
            $this->mailer->send($email);

            return true;
        } catch (TransportExceptionInterface $e) {
            $this->logger->error('Mail „{subject}“ an {to} ließ sich nicht verschicken: {reason}. Prüfe MAILER_DSN.', [
                'subject' => $subject, 'to' => implode(', ', (array) $to), 'reason' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
