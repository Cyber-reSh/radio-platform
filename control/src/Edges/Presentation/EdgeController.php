<?php

declare(strict_types=1);

namespace App\Edges\Presentation;

use App\Accounts\Domain\User;
use App\Edges\Application\EdgeOverview;
use App\Edges\Application\NodeGroups;
use App\Edges\Application\NodeGroupSync;
use App\Edges\Domain\NodeGroup;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Seite „Edge-Server“ für den Betrieb: Knotengruppen pflegen und den Stand der Server sehen. Jede Änderung an einer
 * Gruppe geht sofort nach Consul; gespeichert ist sie auch dann, wenn Consul gerade fehlt.
 */
final readonly class EdgeController
{
    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private NodeGroups $groups,
        private NodeGroupSync $sync,
        private EdgeOverview $overview,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/edges', name: 'api_edges_overview', methods: ['GET'])]
    public function overview(): JsonResponse
    {
        $this->access->requireOperator();

        return new JsonResponse($this->overview->build());
    }

    #[Route('/api/edges/groups', name: 'api_edges_group_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->requireOperator();
        $input = JsonInput::of($request);
        $name = $this->groups->name($input);
        $values = $this->groups->values($input, null);
        if ($this->groups->find($name) !== null) {
            throw ApiException::conflict('group_exists', \sprintf('Eine Knotengruppe „%s“ gibt es schon. Wähle einen anderen Namen oder ändere die bestehende Gruppe.', $name), ['fields' => ['name' => 'Diesen Namen gibt es schon.']]);
        }
        $group = new NodeGroup($name, $values, $this->clock->now());
        $this->em->persist($group);
        $this->audit->record($user, 'edge.group_created', 'node_group', $name, $values);
        $this->em->flush();

        return new JsonResponse(['group' => $group->toArray(), 'sync' => $this->sync->sync()], 201);
    }

    #[Route('/api/edges/groups/{name}', name: 'api_edges_group_update', methods: ['PATCH'])]
    public function update(string $name, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->requireOperator();
        $group = $this->groups->get($name);
        $input = JsonInput::of($request);
        if ($input->has('name') && $input->raw('name') !== $name) {
            $message = 'Der Name einer Gruppe steht in den Namen ihrer Server und lässt sich deshalb nicht ändern. Lege eine neue Gruppe an und lösche danach diese.';
            throw ApiException::invalid($message, ['name' => $message]);
        }
        $before = $group->toArray();
        $values = $this->groups->values($input, $group);
        $group->change($values, $this->clock->now());
        $this->audit->record($user, 'edge.group_updated', 'node_group', $name, ['changed' => array_diff_assoc($group->toArray(), $before)]);
        $this->em->flush();

        return new JsonResponse(['group' => $group->toArray(), 'sync' => $this->sync->sync()]);
    }

    #[Route('/api/edges/groups/{name}', name: 'api_edges_group_delete', methods: ['DELETE'])]
    public function delete(string $name, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->requireOperator();
        $group = $this->groups->get($name);
        $this->em->remove($group);
        $this->audit->record($user, 'edge.group_deleted', 'node_group', $name, $group->toArray());
        $this->em->flush();

        return new JsonResponse([
            'message' => \sprintf('Die Gruppe „%s“ ist gelöscht. Ihre Server nehmen keine neuen Hörer mehr an und werden entfernt, sobald sie leer sind.', $name),
            'sync' => $this->sync->sync(),
        ]);
    }

    /** Schreibt die Gruppen erneut nach Consul, etwa nachdem Consul wieder läuft. */
    #[Route('/api/edges/sync', name: 'api_edges_sync', methods: ['POST'])]
    public function sync(): JsonResponse
    {
        $this->access->requireOperator();

        return new JsonResponse(['sync' => $this->sync->sync()]);
    }
}
