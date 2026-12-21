<?php

declare(strict_types=1);

namespace App\Migration\Presentation;

use App\Accounts\Domain\User;
use App\Migration\Domain\MigrationItem;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Umzugsliste: Stellen, an denen die alten Stream-Adressen eines Senders stehen (Website, Apps, Verzeichnisse),
 * mit dem Stand, ob sie schon auf die Plattform zeigen.
 */
final readonly class MigrationController
{
    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/stations/{slug}/migration-items', name: 'api_migration_list', methods: ['GET'])]
    public function list(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);
        $items = $this->items($station);

        return new JsonResponse([
            'items' => array_map(static fn (MigrationItem $i) => $i->toArray(), $items),
            'kinds' => array_map(static fn (string $k) => ['key' => $k, 'label' => MigrationItem::KIND_LABELS[$k]], MigrationItem::KINDS),
            'summary' => ['total' => \count($items), 'switched' => \count(array_filter($items, static fn (MigrationItem $i) => $i->isSwitched()))],
        ]);
    }

    #[Route('/api/stations/{slug}/migration-items', name: 'api_migration_create', methods: ['POST'])]
    public function create(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $input = JsonInput::of($request);
        $item = new MigrationItem(
            $station,
            (string) $input->string('label', 'Bezeichnung', true, 120),
            self::url($input->string('url', 'Adresse', false, 500)),
            (string) $input->choice('kind', 'Art', MigrationItem::KINDS),
            self::note($input->string('note', 'Notiz', false, 2000, 0, true)),
        );
        $this->em->persist($item);
        $this->audit->record($user, 'station.migration_item_added', 'station', $station->slug(), ['label' => $item->label()]);
        $this->em->flush();

        return new JsonResponse($item->toArray(), 201);
    }

    #[Route('/api/stations/{slug}/migration-items/{id}', name: 'api_migration_update', methods: ['PATCH'])]
    public function update(string $slug, string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $item = $this->find($station, $id);
        $input = JsonInput::of($request);
        $item->update(
            $input->has('label') ? (string) $input->string('label', 'Bezeichnung', true, 120) : $item->label(),
            $input->has('url') ? self::url($input->string('url', 'Adresse', false, 500)) : $item->url(),
            $input->has('kind') ? (string) $input->choice('kind', 'Art', MigrationItem::KINDS) : $item->kind(),
            $input->has('note') ? self::note($input->string('note', 'Notiz', false, 2000, 0, true)) : $item->note(),
        );
        if ($input->has('switched')) {
            $switched = $input->bool('switched', 'Umgestellt');
            if ($switched !== $item->isSwitched()) {
                $item->markSwitched($switched, $this->clock->now());
            }
        }
        $this->audit->record($user, 'station.migration_item_updated', 'station', $station->slug(), ['label' => $item->label(), 'switched' => $item->isSwitched()]);
        $this->em->flush();

        return new JsonResponse($item->toArray());
    }

    #[Route('/api/stations/{slug}/migration-items/{id}', name: 'api_migration_delete', methods: ['DELETE'])]
    public function delete(string $slug, string $id, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $item = $this->find($station, $id);
        $this->em->remove($item);
        $this->audit->record($user, 'station.migration_item_removed', 'station', $station->slug(), ['label' => $item->label()]);
        $this->em->flush();

        return new JsonResponse(['message' => \sprintf('„%s“ ist aus der Umzugsliste entfernt.', $item->label())]);
    }

    private static function url(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $url = trim($url);
        $scheme = parse_url($url, \PHP_URL_SCHEME);
        if (!\in_array($scheme, ['http', 'https'], true) || parse_url($url, \PHP_URL_HOST) === null || filter_var($url, \FILTER_VALIDATE_URL) === false) {
            throw ApiException::invalid(\sprintf('„%s“ ist keine gültige Adresse. Trag sie mit http:// oder https:// ein, etwa https://www.radio.de/s/visador.', $url), ['url' => 'Adresse mit http:// oder https://.']);
        }

        return $url;
    }

    private static function note(?string $note): ?string
    {
        return $note !== null && trim($note) !== '' ? trim($note) : null;
    }

    /** @return list<MigrationItem> */
    private function items(Station $station): array
    {
        /** @var list<MigrationItem> */
        return $this->em->getRepository(MigrationItem::class)->findBy(['station' => $station], ['switched' => 'ASC', 'label' => 'ASC']);
    }

    private function find(Station $station, string $id): MigrationItem
    {
        $item = Uuid::isValid($id) ? $this->em->getRepository(MigrationItem::class)->findOneBy(['id' => Uuid::fromString($id), 'station' => $station]) : null;
        if (!$item instanceof MigrationItem) {
            throw ApiException::notFound('Diesen Eintrag gibt es in der Umzugsliste nicht. Lade die Seite neu.');
        }

        return $item;
    }
}
