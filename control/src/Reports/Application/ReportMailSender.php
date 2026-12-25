<?php

declare(strict_types=1);

namespace App\Reports\Application;

use App\Reports\Domain\ReportMail;
use App\Reports\Domain\ReportRecipient;
use App\Reports\Domain\ReportShare;
use App\Reports\Domain\StationBranding;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Shared\Mail\Mailer;
use App\Stats\Application\PeriodCloser;
use App\Stats\Domain\ReportVersion;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Verschickt die Mediadaten eines Monats: die wichtigsten Zahlen im Text und ein Freigabelink auf den ganzen Bericht. */
final readonly class ReportMailSender
{
    public const CREATED_BY = 'Monatsmail';

    public function __construct(
        private EntityManagerInterface $em,
        private PeriodCloser $closer,
        private MediaReport $report,
        private Mailer $mailer,
        private SettingsRegistry $settings,
        private PlatformConfig $platform,
        private ClockInterface $clock,
    ) {
    }

    /** Gespeichert wird mit dem nächsten flush() des Aufrufers. */
    public function send(ReportMail $mail): bool
    {
        $recipient = $mail->recipient();
        $version = $this->closer->current($recipient->station(), $mail->period())
            ?? throw new \LogicException(\sprintf('Zu %s fehlt die Fassung für %s.', $recipient->station()->slug(), $mail->period()));

        // Bricht der Dienst zwischen Versand und Speichern ab, folgt die Mail noch einmal; an der gleichen Kennung
        // erkennen Mailprogramme die Dopplung.
        return $this->deliver($version, $recipient->email(), self::CREATED_BY, $recipient, \sprintf('report-%s@%s', $mail->id()->toRfc4122(), $this->platform->appHost));
    }

    public function sendTest(ReportVersion $version, string $email): bool
    {
        return $this->deliver($version, $email, $email, null, null);
    }

    private function deliver(ReportVersion $version, string $email, string $createdBy, ?ReportRecipient $recipient, ?string $messageId): bool
    {
        $station = $version->station();
        $report = $this->report->build($version, $this->em->getRepository(StationBranding::class)->findOneBy(['station' => $station]));
        $now = $this->clock->now();
        $expiresAt = $now->modify(\sprintf('+%d days', $this->settings->int('reports.share_default_days')));
        $token = bin2hex(random_bytes(32));
        $sent = $this->mailer->send($email, \sprintf('Mediadaten %s: %s', $report['period_label'], $station->name()), 'media_report', [
            'station' => $station->name(),
            'period' => $report['period_label'],
            'figures' => $this->figures($report['figures']),
            'url' => \sprintf('https://%s/shared#%s', $this->platform->appHost, $token),
            'expires_at' => $expiresAt,
            'unsubscribe_url' => $recipient === null ? null : \sprintf('https://%s/report-mail#%s', $this->platform->appHost, $recipient->token()),
        ], $recipient === null ? [] : [
            // Abmelden mit einem Klick im Mailprogramm (RFC 8058).
            'List-Unsubscribe' => \sprintf('<https://%s/api/report-mail/unsubscribe/%s>', $this->platform->appHost, $recipient->token()),
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ], $messageId);
        if ($sent) {
            $this->em->persist(new ReportShare($station, $version->period(), hash('sha256', $token), $expiresAt, $createdBy, $now, $email, true));
        }

        return $sent;
    }

    /**
     * @param list<array<string, mixed>> $all
     *
     * @return list<array<string, mixed>> die Kennzahlen aus der Einstellung, in deren Reihenfolge und nur mit Wert
     */
    private function figures(array $all): array
    {
        $byKey = array_column($all, null, 'key');

        return array_values(array_filter(
            array_map(static fn (string $key): array => $byKey[$key] ?? [], $this->settings->list('reports.mail_figures')),
            static fn (array $figure): bool => ($figure['raw'] ?? null) !== null,
        ));
    }
}
