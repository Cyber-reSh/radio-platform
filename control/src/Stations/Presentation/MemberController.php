<?php

declare(strict_types=1);

namespace App\Stations\Presentation;

use App\Accounts\Domain\Membership;
use App\Accounts\Domain\User;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

final readonly class MemberController
{
    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private AuditRecorder $audit,
    ) {
    }

    #[Route('/api/stations/{slug}/members', name: 'api_members_list', methods: ['GET'])]
    public function list(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);

        return new JsonResponse(['members' => array_map(static fn (Membership $m) => [
            'user_id' => $m->user()->id()->toRfc4122(),
            'name' => $m->user()->name(),
            'email' => $m->user()->email(),
            'role' => $m->role(),
            'role_label' => Membership::ROLE_LABELS[$m->role()],
            'last_login_at' => $m->user()->lastLoginAt()?->format(\DATE_ATOM),
        ], $this->memberships($station))]);
    }

    #[Route('/api/stations/{slug}/members/{userId}', name: 'api_members_update', methods: ['PATCH'])]
    public function update(string $slug, string $userId, Request $request, #[CurrentUser] User $actor): JsonResponse
    {
        $station = $this->access->manage($slug);
        $membership = $this->find($station, $userId);
        $role = (string) JsonInput::of($request)->choice('role', 'Rolle', Membership::ROLES);
        if ($membership->role() === Membership::ROLE_STATION_ADMIN && $role !== Membership::ROLE_STATION_ADMIN) {
            $this->assertNotLastAdmin($station, $membership);
        }
        $membership->changeRole($role);
        $this->audit->record($actor, 'member.role_changed', 'station', $station->slug(), ['user' => $membership->user()->email(), 'role' => $role]);
        $this->em->flush();

        return new JsonResponse(['role' => $role]);
    }

    #[Route('/api/stations/{slug}/members/{userId}', name: 'api_members_remove', methods: ['DELETE'])]
    public function remove(string $slug, string $userId, #[CurrentUser] User $actor): Response
    {
        $station = $this->access->manage($slug);
        $membership = $this->find($station, $userId);
        if ($membership->role() === Membership::ROLE_STATION_ADMIN) {
            $this->assertNotLastAdmin($station, $membership);
        }
        $this->em->remove($membership);
        $this->audit->record($actor, 'member.removed', 'station', $station->slug(), ['user' => $membership->user()->email()]);
        $this->em->flush();

        return new Response(null, 204);
    }

    /** @return list<Membership> */
    private function memberships(Station $station): array
    {
        /** @var list<Membership> */
        return $this->em->getRepository(Membership::class)->findBy(['station' => $station]);
    }

    private function find(Station $station, string $userId): Membership
    {
        if (!Uuid::isValid($userId)) {
            throw ApiException::notFound('Diese Person gehört nicht zum Team des Senders.');
        }
        $membership = $this->em->createQueryBuilder()
            ->select('m')->from(Membership::class, 'm')
            ->where('m.station = :station')->andWhere('IDENTITY(m.user) = :user')
            ->setParameter('station', $station->id(), UuidType::NAME)
            ->setParameter('user', Uuid::fromString($userId), UuidType::NAME)
            ->getQuery()->getOneOrNullResult();
        if (!$membership instanceof Membership) {
            throw ApiException::notFound('Diese Person gehört nicht zum Team des Senders.');
        }

        return $membership;
    }

    private function assertNotLastAdmin(Station $station, Membership $membership): void
    {
        $admins = array_filter($this->memberships($station), static fn (Membership $m) => $m->role() === Membership::ROLE_STATION_ADMIN);
        if (\count($admins) <= 1) {
            throw ApiException::conflict('last_station_admin', sprintf('%s ist der letzte Sender-Admin. Ernenne erst eine andere Person zum Sender-Admin.', $membership->user()->name()));
        }
    }
}
