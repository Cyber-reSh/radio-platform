<?php

declare(strict_types=1);

namespace App\Shared\Presentation;

use App\Accounts\Domain\User;
use App\Shared\Domain\AuditEvent;
use App\Stations\Application\StationAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final readonly class AuditController
{
    private const PAGE_SIZE = 50;

    public function __construct(private EntityManagerInterface $em, private StationAccess $access)
    {
    }

    #[Route('/api/audit', name: 'api_audit', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $this->access->requireOperator();
        $page = max(1, $request->query->getInt('page', 1));
        /** @var list<AuditEvent> $events */
        $events = $this->em->getRepository(AuditEvent::class)->findBy([], ['createdAt' => 'DESC'], self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE);
        $hasMore = \count($events) > self::PAGE_SIZE;
        $events = \array_slice($events, 0, self::PAGE_SIZE);

        $names = [];
        foreach ($events as $event) {
            if ($event->actorId() !== null) {
                $names[$event->actorId()->toRfc4122()] = null;
            }
        }
        if ($names !== []) {
            /** @var list<User> $users */
            $users = $this->em->getRepository(User::class)->findBy(['id' => array_keys($names)]);
            foreach ($users as $user) {
                $names[$user->id()->toRfc4122()] = $user->name();
            }
        }

        return new JsonResponse([
            'events' => array_map(static fn (AuditEvent $e) => $e->toArray($e->actorId() !== null ? ($names[$e->actorId()->toRfc4122()] ?? null) : 'System'), $events),
            'page' => $page,
            'has_more' => $hasMore,
        ]);
    }
}
