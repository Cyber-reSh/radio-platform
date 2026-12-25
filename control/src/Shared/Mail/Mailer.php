<?php

declare(strict_types=1);

namespace App\Shared\Mail;

use App\Settings\Application\SettingsRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;

/**
 * Verschickt Text-Mails aus templates/mail/. Jede Vorlage bekommt `platform_name` aus den Einstellungen. Scheitert der Versand, steht der Grund im Log und der Aufrufer bekommt false.
 */
final readonly class Mailer
{
    public function __construct(private MailerInterface $mailer, private LoggerInterface $logger, private SettingsRegistry $settings)
    {
    }

    /**
     * @param list<string>|string  $to
     * @param array<string, mixed> $context
     * @param array<string, string> $headers   weitere Kopfzeilen
     * @param ?string $messageId feste Kennung, an der Mailprogramme eine wiederholte Mail erkennen
     */
    public function send(array|string $to, string $subject, string $template, array $context, array $headers = [], ?string $messageId = null): bool
    {
        $email = (new TemplatedEmail())
            ->to(...(array) $to)
            ->subject($subject)
            ->textTemplate('mail/'.$template.'.txt.twig')
            ->context($context + ['platform_name' => $this->settings->string('platform.name')]);
        foreach ($headers as $name => $value) {
            $email->getHeaders()->addTextHeader($name, $value);
        }
        if ($messageId !== null) {
            $email->getHeaders()->addIdHeader('Message-ID', $messageId);
        }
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
