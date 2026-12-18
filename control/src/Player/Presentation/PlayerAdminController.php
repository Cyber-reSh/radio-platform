<?php

declare(strict_types=1);

namespace App\Player\Presentation;

use App\Accounts\Domain\User;
use App\Delivery\Domain\CustomHost;
use App\Player\Application\PlayerHosts;
use App\Player\Application\PlayerOptions;
use App\Player\Application\PlayerScript;
use App\Player\Domain\PlayerWidget;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/** Verwaltung der Player eines Senders: anlegen, ändern, löschen. */
final readonly class PlayerAdminController
{
    private const SRC_PATTERN = '~^[a-z0-9-]{2,40}$~';

    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private PlayerOptions $options,
        private SettingsRegistry $settings,
        private AuditRecorder $audit,
        private ClockInterface $clock,
        private PlayerHosts $hosts,
        private PlayerScript $script,
    ) {
    }

    #[Route('/api/stations/{slug}/players', name: 'api_players_list', methods: ['GET'])]
    public function list(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);

        // Eigene Domains, die bereit sind (DNS und Zertifikat): nur dort kann der Player schon laufen.
        $hosts = array_values(array_map(
            static fn (CustomHost $h): string => $h->host(),
            array_filter($this->em->getRepository(CustomHost::class)->findBy(['station' => $station], ['host' => 'ASC']), static fn (CustomHost $h): bool => $h->isReady()),
        ));

        return new JsonResponse([
            'players' => array_map(static fn (PlayerWidget $p): array => $p->toArray(), $this->players($station)),
            'defaults' => $this->options->defaults($station),
            'limits' => ['max_per_station' => $this->settings->int('player.max_per_station'), 'history_max' => $this->settings->int('player.history_max')],
            'embed' => [
                'base_url' => $this->hosts->baseUrl($station, null),
                'hosts' => $hosts,
                'version' => $this->script->version(),
                'integrity' => $this->script->integrity(),
            ],
        ]);
    }

    #[Route('/api/stations/{slug}/players', name: 'api_players_create', methods: ['POST'])]
    public function create(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $limit = $this->settings->int('player.max_per_station');
        if (\count($this->players($station)) >= $limit) {
            throw new ApiException(422, 'player_limit', \sprintf('Ein Sender kann höchstens %d Player anlegen. Lösche einen Player, den du nicht mehr brauchst, oder frag den Betrieb nach einer höheren Grenze.', $limit));
        }
        $input = JsonInput::of($request);
        $id = Uuid::v7();
        $src = $input->has('src') ? $this->src($input->requiredString('src', 'Kennung für die Statistik', 40)) : 'player-'.mb_substr(str_replace('-', '', $id->toRfc4122()), -6);
        $this->requireFreeSrc($station, $src, null);
        $options = $this->options->normalize($station, $this->optionInput($input));
        $player = new PlayerWidget($station, $input->requiredString('name', 'Name', 80), $src, $options, $this->clock->now(), $id);
        $this->em->persist($player);
        $this->audit->record($user, 'player.created', 'station', $station->slug(), ['player' => $player->id()->toRfc4122(), 'src' => $src]);
        $this->em->flush();

        return new JsonResponse($player->toArray(), 201);
    }

    #[Route('/api/stations/{slug}/players/{id}', name: 'api_players_show', methods: ['GET'])]
    public function show(string $slug, string $id): JsonResponse
    {
        return new JsonResponse($this->find($this->access->view($slug), $id)->toArray());
    }

    #[Route('/api/stations/{slug}/players/{id}', name: 'api_players_update', methods: ['PATCH'])]
    public function update(string $slug, string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $player = $this->find($station, $id);
        $input = JsonInput::of($request);
        $src = $input->has('src') ? $this->src($input->requiredString('src', 'Kennung für die Statistik', 40)) : $player->src();
        $this->requireFreeSrc($station, $src, $player);
        $player->update(
            $input->has('name') ? $input->requiredString('name', 'Name', 80) : $player->name(),
            $src,
            $this->options->normalize($station, $this->optionInput($input), $player->options()),
            $input->has('enabled') ? $input->bool('enabled', 'Player aktiv') : $player->isEnabled(),
            $this->clock->now(),
        );
        $this->audit->record($user, 'player.updated', 'station', $station->slug(), ['player' => $player->id()->toRfc4122(), 'src' => $src, 'enabled' => $player->isEnabled()]);
        $this->em->flush();

        return new JsonResponse($player->toArray());
    }

    #[Route('/api/stations/{slug}/players/{id}', name: 'api_players_delete', methods: ['DELETE'])]
    public function delete(string $slug, string $id, #[CurrentUser] User $user): Response
    {
        $station = $this->access->manage($slug);
        $player = $this->find($station, $id);
        $this->audit->record($user, 'player.deleted', 'station', $station->slug(), ['player' => $player->id()->toRfc4122(), 'src' => $player->src()]);
        $this->em->remove($player);
        $this->em->flush();

        return new Response(null, 204);
    }

    /** @return list<PlayerWidget> */
    private function players(Station $station): array
    {
        /** @var list<PlayerWidget> */
        return $this->em->getRepository(PlayerWidget::class)->findBy(['station' => $station], ['name' => 'ASC']);
    }

    private function find(Station $station, string $id): PlayerWidget
    {
        $player = Uuid::isValid($id) ? $this->em->getRepository(PlayerWidget::class)->findOneBy(['station' => $station, 'id' => Uuid::fromString($id)]) : null;
        if (!$player instanceof PlayerWidget) {
            throw ApiException::notFound('Diesen Player gibt es bei diesem Sender nicht. Lade die Liste der Player neu.');
        }

        return $player;
    }

    private function src(string $src): string
    {
        if (preg_match(self::SRC_PATTERN, $src) !== 1) {
            $message = 'Die Kennung für die Statistik besteht aus 2 bis 40 Kleinbuchstaben, Ziffern und Bindestrichen, zum Beispiel hlsports-seitenleiste.';
            throw ApiException::invalid($message, ['src' => $message]);
        }

        return $src;
    }

    private function requireFreeSrc(Station $station, string $src, ?PlayerWidget $self): void
    {
        $other = $this->em->getRepository(PlayerWidget::class)->findOneBy(['station' => $station, 'src' => $src]);
        if ($other instanceof PlayerWidget && $other !== $self) {
            throw new ApiException(422, 'src_taken', \sprintf('Die Kennung „%s“ trägt schon der Player „%s“. Wähle eine andere, damit die Statistik beide trennen kann.', $src, $other->name()), ['fields' => ['src' => 'Schon vergeben.']]);
        }
    }

    /** @return array<string, mixed> */
    private function optionInput(JsonInput $input): array
    {
        $raw = $input->has('options') ? $input->raw('options') : [];
        if (!\is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw ApiException::invalid('„options“ muss ein Objekt sein, zum Beispiel {"stream": "mp3"}.', ['options' => 'Objekt erwartet.']);
        }

        /** @var array<string, mixed> $raw */
        return $raw;
    }
}
