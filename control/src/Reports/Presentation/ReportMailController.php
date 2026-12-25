<?php

declare(strict_types=1);

namespace App\Reports\Presentation;

use App\Accounts\Domain\User;
use App\Reports\Application\ReportMailPlanner;
use App\Reports\Application\ReportMailSender;
use App\Reports\Domain\ReportMail;
use App\Reports\Domain\ReportMailPlan;
use App\Reports\Domain\ReportRecipient;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Mail\SpamFolderNotice;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use App\Stats\Application\PeriodCloser;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/** Monatlicher Versand der Mediadaten: Schalter, Versandtag und Empfänger eines Senders. */
#[Route('/api/stations/{slug}/report-mail')]
final readonly class ReportMailController
{
    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private ReportMailPlanner $planner,
        private ReportMailSender $sender,
        private PeriodCloser $closer,
        private SettingsRegistry $settings,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'api_report_mail_show', methods: ['GET'])]
    public function show(string $slug): JsonResponse
    {
        return new JsonResponse($this->present($this->access->manage($slug)));
    }

    #[Route('', name: 'api_report_mail_update', methods: ['PUT'])]
    public function update(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $input = JsonInput::of($request);
        $plan = $this->plan($station);
        $active = $input->bool('active', 'Jeden Monat verschicken', $plan->isActive());
        $day = $input->int('send_day', 'Versandtag', false, 1, ReportMailPlan::LAST_SEND_DAY) ?? $plan->sendDay();
        $plan->change($active, $day, $this->clock->now());
        $this->em->persist($plan);
        $this->audit->record($user, 'station.report_mail_changed', 'station', $station->slug(), ['active' => $active, 'send_day' => $day]);
        $this->em->flush();

        return new JsonResponse($this->present($station));
    }

    #[Route('/recipients', name: 'api_report_mail_recipient_add', methods: ['POST'])]
    public function add(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $email = JsonInput::of($request)->email('email');
        $recipients = $this->recipients($station);
        foreach ($recipients as $recipient) {
            if ($recipient->email() !== $email) {
                continue;
            }
            $message = $recipient->isSubscribed()
                ? \sprintf('%s steht schon in der Liste.', $email)
                : \sprintf('%s hat sich von den Mediadaten abgemeldet. Wieder anmelden geht nur über den Link am Ende der letzten Mail an diese Adresse.', $email);
            throw ApiException::conflict($recipient->isSubscribed() ? 'recipient_exists' : 'recipient_unsubscribed', $message);
        }
        $max = $this->settings->int('reports.mail_max_recipients');
        if (\count($recipients) >= $max) {
            throw ApiException::conflict('too_many_recipients', \sprintf('Ein Sender kann höchstens %d Empfänger eintragen. Entferne zuerst eine andere Adresse.', $max));
        }
        $this->em->persist(new ReportRecipient($station, $email, $user->getUserIdentifier(), $this->clock->now()));
        $this->audit->record($user, 'station.report_recipient_added', 'station', $station->slug(), ['email' => $email]);
        $this->em->flush();

        return new JsonResponse($this->present($station), 201);
    }

    #[Route('/recipients/{id}', name: 'api_report_mail_recipient_remove', methods: ['DELETE'])]
    public function remove(string $slug, string $id, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $recipient = Uuid::isValid($id) ? $this->em->getRepository(ReportRecipient::class)->findOneBy(['id' => Uuid::fromString($id), 'station' => $station]) : null;
        if (!$recipient instanceof ReportRecipient) {
            throw ApiException::notFound('Diesen Empfänger gibt es bei diesem Sender nicht mehr. Lade die Seite neu.');
        }
        if (!$recipient->isSubscribed()) {
            throw ApiException::conflict('recipient_unsubscribed', \sprintf('%s hat sich selbst abgemeldet. Der Eintrag bleibt stehen, damit die Adresse nicht versehentlich wieder aufgenommen wird. Mails bekommt sie keine.', $recipient->email()));
        }
        $this->em->remove($recipient);
        $this->audit->record($user, 'station.report_recipient_removed', 'station', $station->slug(), ['email' => $recipient->email()]);
        $this->em->flush();

        return new JsonResponse($this->present($station));
    }

    /** Schickt den letzten abgeschlossenen Monat an das angemeldete Konto. */
    #[Route('/test', name: 'api_report_mail_test', methods: ['POST'])]
    public function test(string $slug, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $version = $this->closer->versions($station)[0]
            ?? throw ApiException::conflict('no_report', 'Für diesen Sender ist noch kein Monat abgeschlossen. Ein Testversand geht, sobald es die ersten Mediadaten gibt.');
        if (!$this->sender->sendTest($version, $user->email())) {
            throw new ApiException(503, 'mail_failed', 'Die Testmail ließ sich nicht verschicken. Versuch es später noch einmal; bleibt der Fehler, frag den Betreiber nach dem Mailversand.');
        }
        $this->audit->record($user, 'station.report_mail_tested', 'station', $station->slug(), ['period' => $version->period()]);
        $this->em->flush();

        return new JsonResponse(['message' => SpamFolderNotice::append(\sprintf('Wir haben eine Testmail an %s geschickt.', $user->email()))], 202);
    }

    private function plan(Station $station): ReportMailPlan
    {
        return $this->em->getRepository(ReportMailPlan::class)->findOneBy(['station' => $station])
            ?? new ReportMailPlan($station, $this->settings->int('reports.mail_send_day'));
    }

    /** @return list<ReportRecipient> */
    private function recipients(Station $station): array
    {
        /** @var list<ReportRecipient> $recipients */
        $recipients = $this->em->getRepository(ReportRecipient::class)->findBy(['station' => $station], ['email' => 'ASC']);

        return $recipients;
    }

    /** @return array<string, mixed> */
    private function present(Station $station): array
    {
        $plan = $this->plan($station);
        $next = $plan->isActive() ? $this->planner->next($plan) : null;
        $latest = $this->latestMails($station);

        return [
            'active' => $plan->isActive(),
            'send_day' => $plan->sendDay(),
            // Vorher ist der Vormonat noch nicht abgeschlossen.
            'earliest_day' => min(ReportMailPlan::LAST_SEND_DAY, $this->settings->int('stats.period_close_delay') + 1),
            'last_send_day' => ReportMailPlan::LAST_SEND_DAY,
            'next' => $next === null ? null : ['at' => $next['at']->format(\DATE_ATOM), 'period' => $next['period']],
            'link_days' => $this->settings->int('reports.share_default_days'),
            'recipients' => array_map(fn (ReportRecipient $r): array => [
                'id' => $r->id()->toRfc4122(),
                'email' => $r->email(),
                'unsubscribed_at' => $r->unsubscribedAt()?->format(\DATE_ATOM),
                'last_mail' => isset($latest[$r->id()->toRfc4122()]) ? $this->presentMail($latest[$r->id()->toRfc4122()]) : null,
            ], $this->recipients($station)),
        ];
    }

    /** @return array<string, mixed> */
    private function presentMail(ReportMail $mail): array
    {
        return [
            'period' => $mail->period(),
            'sent_at' => $mail->sentAt()?->format(\DATE_ATOM),
            'state' => match (true) {
                $mail->sentAt() !== null => 'sent',
                $mail->failures() > $this->settings->int('reports.mail_retries') => 'failed',
                $mail->failures() > 0 => 'retrying',
                default => 'pending',
            },
        ];
    }

    /** @return array<string, ReportMail> die jüngste Mail je Empfänger */
    private function latestMails(Station $station): array
    {
        /** @var list<ReportMail> $mails */
        $mails = $this->em->createQuery('SELECT m FROM '.ReportMail::class.' m JOIN m.recipient r WHERE r.station = :station ORDER BY m.period ASC')
            ->setParameter('station', $station)->getResult();
        $latest = [];
        foreach ($mails as $mail) {
            $latest[$mail->recipient()->id()->toRfc4122()] = $mail;
        }

        return $latest;
    }
}
