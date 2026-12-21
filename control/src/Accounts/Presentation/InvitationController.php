<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Application\PasswordPolicy;
use App\Accounts\Domain\Invitation;
use App\Accounts\Domain\Membership;
use App\Accounts\Domain\User;
use App\Accounts\Infrastructure\LoginAuthenticator;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Application\PlatformConfig;
use App\Shared\Mail\Mailer;
use App\Shared\Mail\SpamFolderNotice;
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
    public const ROLE_OPERATOR = 'operator';
    private const ROLE_LABELS = [self::ROLE_OPERATOR => 'Betrieb', Membership::ROLE_STATION_ADMIN => 'Sender-Admin', Membership::ROLE_STATION_TEAM => 'Sender-Team', Membership::ROLE_ADVERTISER => 'Werbekunde'];

    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private SettingsRegistry $settings,
        private Mailer $mailer,
        private PlatformConfig $platform,
        private AuditRecorder $audit,
        private ClockInterface $clock,
        private PasswordPolicy $passwordPolicy,
        private UserPasswordHasherInterface $hasher,
        private Security $security,
    ) {
    }

    #[Route('/api/invitations', name: 'api_invitations_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $actor): JsonResponse
    {
        $input = JsonInput::of($request);
        $email = $input->email('email');
        $role = (string) $input->choice('role', 'Rolle', array_keys(self::ROLE_LABELS));
        $station = null;
        if ($role === self::ROLE_OPERATOR) {
            $this->access->requireOperator();
        } else {
            $station = $this->access->manage($input->requiredString('station', 'Sender', 40));
        }

        $existing = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($existing !== null) {
            if ($station === null) {
                throw ApiException::conflict('user_exists', sprintf('Für %s gibt es schon ein Konto.', $email));
            }
            foreach ($existing->memberships() as $membership) {
                if ($membership->station()->id()->equals($station->id())) {
                    throw ApiException::conflict('already_member', sprintf('%s gehört schon zum Team von %s.', $email, $station->name()));
                }
            }
            $this->em->persist(new Membership($existing, $station, $role, $this->clock->now()));
            $this->audit->record($actor, 'member.added', 'station', $station->slug(), ['user' => $email, 'role' => $role]);
            $this->em->flush();
            $this->mailer->send($email, sprintf('Du bist jetzt im Team von %s', $station->name()), 'member_added', [
                'name' => $existing->name(), 'station' => $station->name(), 'role' => self::ROLE_LABELS[$role],
                'invited_by' => $actor->name(), 'url' => 'https://'.$this->platform->appHost.'/',
            ]);

            return new JsonResponse(['message' => SpamFolderNotice::append(sprintf('%s gehört jetzt zum Team von %s. Wir haben eine Mail mit dem Hinweis geschickt.', $email, $station->name()))], 201);
        }

        $token = bin2hex(random_bytes(32));
        $hours = $this->settings->int('auth.invitation_ttl_hours');
        $expiresAt = $this->clock->now()->modify(sprintf('+%d hours', $hours));
        $this->em->persist(new Invitation(hash('sha256', $token), $email, $station, $role, $actor, $expiresAt, $this->clock->now()));
        $this->audit->record($actor, 'invitation.created', $station !== null ? 'station' : 'platform', $station?->slug(), ['email' => $email, 'role' => $role]);
        $this->em->flush();

        $sent = $this->mailer->send($email, $station !== null ? sprintf('Einladung ins Team von %s', $station->name()) : sprintf('Einladung in den Betrieb von %s', $this->settings->string('platform.name')), 'invitation', [
            'station' => $station?->name(), 'role' => self::ROLE_LABELS[$role], 'invited_by' => $actor->name(),
            'url' => sprintf('https://%s/invite#%s', $this->platform->appHost, $token),
            'expires_at' => $expiresAt, 'hours' => $hours,
        ]);
        if (!$sent) {
            throw new ApiException(502, 'mail_failed', 'Die Einladung ist angelegt, die Mail ließ sich aber nicht verschicken. Prüfe die Mail-Einstellungen des Servers (MAILER_DSN) und lade erneut ein.');
        }

        return new JsonResponse(['message' => SpamFolderNotice::append(sprintf('Wir haben %s eine Einladung geschickt. Sie gilt %d Stunden.', $email, $hours))], 201);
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
            'role_label' => self::ROLE_LABELS[$invitation->role()] ?? $invitation->role(),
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
            throw ApiException::conflict('user_exists', 'Für diese E-Mail-Adresse gibt es schon ein Konto. Melde dich damit an.');
        }

        $user = new User($invitation->email(), $name, $invitation->role() === self::ROLE_OPERATOR, $this->clock->now());
        $user->setPasswordHash($this->hasher->hashPassword($user, $password));
        $this->em->persist($user);
        if ($invitation->station() !== null) {
            $this->em->persist(new Membership($user, $invitation->station(), $invitation->role(), $this->clock->now()));
        }
        $invitation->accept($this->clock->now());
        $this->audit->record($user, 'invitation.accepted', 'user', $user->id()->toRfc4122(), ['role' => $invitation->role(), 'station' => $invitation->station()?->slug()]);
        $this->em->flush();
        $this->em->refresh($user);

        $this->security->login($user, LoginAuthenticator::class, 'main');

        return new JsonResponse(UserPresenter::me($user), 201);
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
