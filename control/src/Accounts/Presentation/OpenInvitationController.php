<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Application\InvitationSender;
use App\Accounts\Domain\Invitation;
use App\Accounts\Domain\User;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Stations\Application\StationAccess;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/** Einladungen, die noch niemand angenommen hat: ansehen, erneut schicken, zurückziehen. Rechte wie beim Einladen. */
final readonly class OpenInvitationController
{
    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private InvitationSender $sender,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    /** Mit `station` die Einladungen ins Team eines Senders, ohne die in den Betrieb. */
    #[Route('/api/invitations', name: 'api_invitations_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $slug = $request->query->getString('station');
        $station = null;
        if ($slug === '') {
            $this->access->requireOperator();
        } else {
            $station = $this->access->manage($slug);
        }
        $now = $this->clock->now();
        /** @var list<Invitation> $open */
        $open = $this->em->getRepository(Invitation::class)->findBy(['station' => $station, 'acceptedAt' => null], ['createdAt' => 'DESC', 'id' => 'DESC']);

        return new JsonResponse(['invitations' => array_map(static fn (Invitation $i): array => [
            'id' => $i->id()->toRfc4122(),
            'email' => $i->email(),
            'role' => $i->role(),
            'role_label' => $i->roleLabel(),
            'invited_by' => $i->invitedBy()?->name(),
            'created_at' => $i->createdAt()->format(\DATE_ATOM),
            'expires_at' => $i->expiresAt()->format(\DATE_ATOM),
            'expired' => !$i->isUsable($now),
        ], $open)]);
    }

    /** Neuer Link mit neuer Frist an dieselbe Adresse; der bisherige Link gilt danach nicht mehr. */
    #[Route('/api/invitations/{id}/resend', name: 'api_invitations_resend', methods: ['POST'])]
    public function resend(string $id, #[CurrentUser] User $actor): JsonResponse
    {
        $invitation = $this->find($id);

        return new JsonResponse(['message' => $this->sender->invite($actor, $invitation->email(), $invitation->role(), $invitation->station(), resend: true)], 201);
    }

    #[Route('/api/invitations/{id}', name: 'api_invitations_revoke', methods: ['DELETE'])]
    public function revoke(string $id, #[CurrentUser] User $actor): Response
    {
        $invitation = $this->find($id);
        $station = $invitation->station();
        $this->em->remove($invitation);
        $this->audit->record($actor, 'invitation.revoked', $station !== null ? 'station' : 'platform', $station?->slug(), ['email' => $invitation->email(), 'role' => $invitation->role()]);
        $this->em->flush();

        return new Response(null, 204);
    }

    /** Eine fremde Einladung bekommt dieselbe Antwort wie eine, die es nicht gibt. */
    private function find(string $id): Invitation
    {
        $invitation = Uuid::isValid($id) ? $this->em->find(Invitation::class, Uuid::fromString($id)) : null;
        if ($invitation !== null && $invitation->isOpen() && $this->mayManage($invitation)) {
            return $invitation;
        }

        throw ApiException::notFound('Diese Einladung ist nicht mehr offen: Sie wurde schon angenommen oder zurückgezogen. Lade die Seite neu, dann siehst du den aktuellen Stand.');
    }

    private function mayManage(Invitation $invitation): bool
    {
        $station = $invitation->station();
        try {
            $station === null ? $this->access->requireOperator() : $this->access->manage($station->slug());
        } catch (ApiException) {
            return false;
        }

        return true;
    }
}
