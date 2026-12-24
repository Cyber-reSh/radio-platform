<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Domain\Passkey;
use App\Accounts\Domain\SecondFactor;
use App\Accounts\Domain\User;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Stations\Application\StationAccess;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/** Alle Konten der Plattform, nur für Betreiber: ansehen, sperren, entsperren, zweiten Faktor zurücksetzen. */
#[Route('/api/accounts')]
final readonly class AccountListController
{
    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'api_accounts_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $actor): JsonResponse
    {
        $this->access->requireOperator();
        /** @var list<User> $users */
        $users = $this->em->createQuery('SELECT u, m, s FROM '.User::class.' u LEFT JOIN u.memberships m LEFT JOIN m.station s ORDER BY u.name ASC, u.email ASC')->getResult();
        $secured = array_fill_keys(array_column($this->em->createQuery('SELECT IDENTITY(f.user) AS id FROM '.SecondFactor::class.' f')->getArrayResult(), 'id'), true);
        $passkeys = array_column($this->em->createQuery('SELECT IDENTITY(p.user) AS id, COUNT(p.id) AS total FROM '.Passkey::class.' p GROUP BY p.user')->getArrayResult(), 'total', 'id');

        return new JsonResponse(['accounts' => array_map(static function (User $user) use ($actor, $secured, $passkeys): array {
            $id = $user->id()->toRfc4122();

            return self::present($user, $actor, isset($secured[$id]), (int) ($passkeys[$id] ?? 0));
        }, $users)]);
    }

    #[Route('/{id}/lock', name: 'api_accounts_lock', methods: ['POST'])]
    public function lock(string $id, #[CurrentUser] User $actor): JsonResponse
    {
        $user = $this->find($id);
        if ($user->id()->equals($actor->id())) {
            throw ApiException::conflict('own_account', 'Dein eigenes Konto kannst du nicht sperren, sonst käme niemand mehr hinein. Bitte einen anderen Betreiber darum.');
        }
        if (!$user->isLocked()) {
            $user->lock($this->clock->now());
            $this->audit->record($actor, 'account.locked', 'user', $user->id()->toRfc4122(), ['email' => $user->email()]);
            $this->em->flush();
        }

        return $this->row($user, $actor);
    }

    #[Route('/{id}/unlock', name: 'api_accounts_unlock', methods: ['POST'])]
    public function unlock(string $id, #[CurrentUser] User $actor): JsonResponse
    {
        $user = $this->find($id);
        if ($user->isLocked()) {
            $user->unlock();
            $this->audit->record($actor, 'account.unlocked', 'user', $user->id()->toRfc4122(), ['email' => $user->email()]);
            $this->em->flush();
        }

        return $this->row($user, $actor);
    }

    /** Für Personen, die weder App noch Wiederherstellungscode haben. */
    #[Route('/{id}/second-factor/reset', name: 'api_accounts_reset_second_factor', methods: ['POST'])]
    public function resetSecondFactor(string $id, #[CurrentUser] User $actor): JsonResponse
    {
        $user = $this->find($id);
        $factor = $this->em->getRepository(SecondFactor::class)->findOneBy(['user' => $user]);
        if ($factor === null) {
            throw ApiException::conflict('second_factor_missing', 'Dieses Konto hat keinen zweiten Faktor mehr. Lade die Seite neu, dann siehst du den aktuellen Stand.');
        }
        $this->em->remove($factor);
        $this->audit->record($actor, 'account.second_factor_reset', 'user', $user->id()->toRfc4122(), ['email' => $user->email()]);
        $this->em->flush();

        return $this->row($user, $actor);
    }

    private function find(string $id): User
    {
        $this->access->requireOperator();
        $user = Uuid::isValid($id) ? $this->em->find(User::class, Uuid::fromString($id)) : null;

        return $user ?? throw ApiException::notFound('Dieses Konto gibt es nicht mehr. Lade die Seite neu, dann siehst du den aktuellen Stand.');
    }

    private function row(User $user, User $actor): JsonResponse
    {
        return new JsonResponse(self::present(
            $user,
            $actor,
            $this->em->getRepository(SecondFactor::class)->count(['user' => $user]) > 0,
            $this->em->getRepository(Passkey::class)->count(['user' => $user]),
        ));
    }

    /** @return array<string, mixed> */
    private static function present(User $user, User $actor, bool $secondFactor, int $passkeys): array
    {
        return [
            'id' => $user->id()->toRfc4122(),
            'name' => $user->name(),
            'email' => $user->email(),
            'is_operator' => $user->isOperator(),
            'is_self' => $user->id()->equals($actor->id()),
            'memberships' => UserPresenter::memberships($user),
            'created_at' => $user->createdAt()->format(\DATE_ATOM),
            'last_login_at' => $user->lastLoginAt()?->format(\DATE_ATOM),
            'locked_at' => $user->lockedAt()?->format(\DATE_ATOM),
            'second_factor' => $secondFactor,
            'passkeys' => $passkeys,
        ];
    }
}
