<?php

declare(strict_types=1);

namespace App\Reports\Presentation;

use App\Reports\Domain\ReportRecipient;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use App\Shared\Presentation\LinkToken;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Ab- und Anmelden der monatlichen Mediadaten ohne Konto, über den Link in der Mail. */
#[Route('/api/report-mail')]
final readonly class ReportMailSubscriptionController
{
    public function __construct(private EntityManagerInterface $em, private AuditRecorder $audit, private ClockInterface $clock)
    {
    }

    /** Nur Auskunft: Mailprogramme rufen Links vorab auf, das darf niemanden abmelden. */
    #[Route('', name: 'api_report_mail_subscription', methods: ['GET'])]
    public function show(Request $request): JsonResponse
    {
        return $this->respond($this->recipient(LinkToken::from($request)));
    }

    #[Route('', name: 'api_report_mail_subscription_change', methods: ['PUT'])]
    public function change(Request $request): JsonResponse
    {
        $recipient = $this->recipient(LinkToken::from($request));
        $subscribed = JsonInput::of($request)->bool('subscribed', 'Mediadaten bekommen');
        $this->apply($recipient, $subscribed);

        return $this->respond($recipient);
    }

    /**
     * Abmelden mit einem Klick im Mailprogramm (RFC 8058). Der Mailanbieter ruft diese Adresse selbst auf, deshalb
     * steht das Token im Pfad; es erlaubt nur das Ab- und Anmelden.
     */
    #[Route('/unsubscribe/{token}', name: 'api_report_mail_one_click', requirements: ['token' => '[a-f0-9]{64}'], methods: ['POST'])]
    public function oneClick(string $token): Response
    {
        $this->apply($this->recipient($token), false);

        return new Response(null, 204);
    }

    private function apply(ReportRecipient $recipient, bool $subscribed): void
    {
        if ($recipient->isSubscribed() === $subscribed) {
            return;
        }
        if ($subscribed) {
            $recipient->resubscribe($this->clock->now());
        } else {
            $recipient->unsubscribe($this->clock->now());
        }
        $this->audit->record(null, $subscribed ? 'station.report_recipient_resubscribed' : 'station.report_recipient_unsubscribed', 'station', $recipient->station()->slug(), ['email' => $recipient->email()]);
        $this->em->flush();
    }

    private function recipient(string $token): ReportRecipient
    {
        return $this->em->getRepository(ReportRecipient::class)->findOneBy(['token' => $token])
            ?? throw ApiException::notFound('Diese Adresse steht in keiner Empfängerliste mehr, du bekommst also keine Mediadaten. Kommt trotzdem eine Mail, nimm den Link aus der neuesten.');
    }

    private function respond(ReportRecipient $recipient): JsonResponse
    {
        return new JsonResponse([
            'station' => $recipient->station()->name(),
            'email' => $recipient->email(),
            'subscribed' => $recipient->isSubscribed(),
        ], 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
