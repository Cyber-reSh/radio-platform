<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Application\InvitationClaims;
use App\Accounts\Application\InvitationSender;
use App\Accounts\Application\PasswordPolicy;
use App\Accounts\Domain\Invitation;
use App\Accounts\Domain\User;
use App\Accounts\Infrastructure\LoginAuthenticator;
use App\Shared\Application\ApiException;
use App\Shared\Presentation\JsonInput;
use App\Shared\Presentation\LinkToken;
use App\Stations\Application\StationAccess;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class InvitationController
{
    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private InvitationSender $sender,
        private ClockInterface $clock,
        private PasswordPolicy $passwordPolicy,
        private UserPasswordHasherInterface $hasher,
        private Security $security,
        private InvitationClaims $claims,
        private UserPresenter $presenter,
    ) {
    }

    #[Route('/api/invitations', name: 'api_invitations_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $actor): JsonResponse
    {
        $input = JsonInput::of($request);
        $email = $input->email('email');
        $role = (string) $input->choice('role', 'Rolle', array_keys(Invitation::ROLE_LABELS));
        $station = null;
        if ($role === Invitation::ROLE_OPERATOR) {
            $this->access->requireOperator();
        } else {
            $station = $this->access->manage($input->requiredString('station', 'Sender', 40));
        }

        return new JsonResponse(['message' => $this->sender->invite($actor, $email, $role, $station)], 201);
    }

    /** Einladung zum Token aus der Kopfzeile X-Link-Token. */
    #[Route('/api/invitation', name: 'api_invitation_show', methods: ['GET'])]
    public function showByHeader(Request $request): JsonResponse
    {
        return $this->show(LinkToken::from($request));
    }

    #[Route('/api/invitation/accept', name: 'api_invitation_accept', methods: ['POST'])]
    public function acceptByHeader(Request $request): JsonResponse
    {
        return $this->accept(LinkToken::from($request), $request);
    }

    /** Für Links aus älteren Mails, die das Token im Pfad tragen. */
    #[Route('/api/invitations/{token}', name: 'api_invitations_show', methods: ['GET'], requirements: ['token' => '[a-f0-9]{64}'])]
    public function show(string $token): JsonResponse
    {
        $invitation = $this->find($token);

        return new JsonResponse([
            'email' => $invitation->email(),
            'station' => $invitation->station()?->name(),
            'role' => $invitation->role(),
            'role_label' => $invitation->roleLabel(),
            'invited_by' => $invitation->invitedBy()?->name(),
            'expires_at' => $invitation->expiresAt()->format(\DATE_ATOM),
        ]);
    }

    #[Route('/api/invitations/{token}/accept', name: 'api_invitations_accept', methods: ['POST'], requirements: ['token' => '[a-f0-9]{64}'])]
    public function accept(string $token, Request $request): JsonResponse
    {
        $invitation = $this->find($token);
        $input = JsonInput::of($request);
        $name = $input->requiredString('name', 'Name', 120);
        $password = (string) $input->raw('password');
        if (($problem = $this->passwordPolicy->check($password)) !== null) {
            throw ApiException::invalid($problem, ['password' => $problem]);
        }
        if ($this->em->getRepository(User::class)->findOneBy(['email' => $invitation->email()]) !== null) {
            throw ApiException::conflict('user_exists', 'Für diese E-Mail-Adresse gibt es schon ein Konto. Melde dich damit an, dann gilt auch diese Einladung.');
        }

        $user = new User($invitation->email(), $name, false, $this->clock->now());
        $user->setPasswordHash($this->hasher->hashPassword($user, $password));
        $this->em->persist($user);
        $this->claims->claim($user, $invitation);
        $this->em->flush();
        $this->em->refresh($user);

        $this->security->login($user, LoginAuthenticator::class, 'main');

        return new JsonResponse($this->presenter->me($user), 201);
    }

    private function find(string $token): Invitation
    {
        $invitation = $this->em->getRepository(Invitation::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        if ($invitation === null || !$invitation->isUsable($this->clock->now())) {
            throw ApiException::notFound('Diese Einladung gibt es nicht, sie wurde schon angenommen oder sie ist abgelaufen. Bitte die Person, die dich eingeladen hat, um eine neue Einladung.');
        }

        return $invitation;
    }
}
