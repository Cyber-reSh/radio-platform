<?php

declare(strict_types=1);

namespace App\Video\Presentation;

use App\Accounts\Domain\User;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Infrastructure\Crypto;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use App\Video\Application\IngestAuth;
use App\Video\Application\VideoIngest;
use App\Video\Application\VideoLadder;
use App\Video\Domain\VideoChannel;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Der Videokanal eines Senders in der Oberfläche: einschalten, Streamschlüssel erzeugen, Leiter der Qualitäten. */
final readonly class VideoController
{
    /** Länge eines Streamschlüssels in Zeichen (Buchstaben und Ziffern, rund 230 Bit). */
    private const KEY_LENGTH = 40;

    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private VideoIngest $ingest,
        private VideoLadder $ladder,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/stations/{slug}/video', name: 'api_stations_video', methods: ['GET'])]
    public function show(string $slug): JsonResponse
    {
        $station = $this->access->manage($slug);

        return new JsonResponse($this->state($station, $this->channel($station)));
    }

    #[Route('/api/stations/{slug}/video', name: 'api_stations_video_update', methods: ['PATCH'])]
    public function update(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $input = JsonInput::of($request);
        $now = $this->clock->now();
        $channel = $this->channel($station) ?? new VideoChannel($station, $now);
        $changes = [];

        if ($input->has('enabled')) {
            $enabled = $input->bool('enabled', 'Video');
            if ($enabled && !$this->ingest->available()) {
                throw ApiException::invalid((string) $this->ingest->unavailableReason(), ['enabled' => 'Video ist auf dieser Plattform nicht eingerichtet.']);
            }
            if ($enabled && !$channel->hasKey()) {
                throw ApiException::invalid('Dem Sender fehlt noch ein Streamschlüssel. Erzeuge zuerst einen und trag ihn im Sendeprogramm ein, dann lässt sich Video einschalten.', ['enabled' => 'Es gibt noch keinen Streamschlüssel.']);
            }
            $channel->setEnabled($enabled, $now);
            $changes[] = 'enabled';
        }
        if ($input->has('ladder')) {
            $ladder = $input->raw('ladder') === null ? null : VideoLadder::check($input->raw('ladder'));
            if (\is_string($ladder)) {
                throw ApiException::invalid($ladder, ['ladder' => $ladder]);
            }
            $channel->setLadder($ladder, $now);
            $changes[] = 'ladder';
        }

        $this->em->persist($channel);
        $this->audit->record($user, 'video.updated', 'station', $station->slug(), ['fields' => $changes]);
        $this->em->flush();

        return new JsonResponse($this->state($station, $channel));
    }

    #[Route('/api/stations/{slug}/video/key', name: 'api_stations_video_key', methods: ['POST'])]
    public function changeKey(string $slug, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $now = $this->clock->now();
        $channel = $this->channel($station) ?? new VideoChannel($station, $now);
        $key = Crypto::randomSecret(self::KEY_LENGTH);
        $channel->changeKey($key, $now);
        $this->em->persist($channel);
        $this->audit->record($user, 'video.key_changed', 'station', $station->slug());
        $this->em->flush();

        return new JsonResponse($this->state($station, $channel, $key) + [
            'key' => $key,
            'message' => 'Der Streamschlüssel steht nur jetzt hier: Kopier die Adresse in dein Sendeprogramm. Der bisherige Schlüssel gilt ab sofort nicht mehr; eine laufende Übertragung bleibt bis zum nächsten Verbinden bestehen.',
        ]);
    }

    private function channel(Station $station): ?VideoChannel
    {
        return $this->em->getRepository(VideoChannel::class)->findOneBy(['station' => $station]);
    }

    /** @return array<string, mixed> */
    private function state(Station $station, ?VideoChannel $channel, ?string $key = null): array
    {
        $rejected = $channel?->lastRejectedCode();

        return [
            'available' => $this->ingest->available(),
            'unavailable_reason' => $this->ingest->unavailableReason(),
            'enabled' => $channel?->isEnabled() ?? false,
            'key_set' => $channel?->hasKey() ?? false,
            'ladder' => $channel?->ladder(),
            'platform_ladder' => $this->ladder->platform(),
            'ingest' => $this->ingest->addresses($station->slug(), $key),
            'connected' => $channel?->connectedAt() !== null,
            'connected_at' => $channel?->connectedAt()?->format(\DATE_ATOM),
            'protocol' => $channel?->connectedProtocol(),
            'last_rejected' => $rejected === null ? null : [
                'at' => $channel->lastRejectedAt()?->format(\DATE_ATOM),
                'code' => $rejected,
                'message' => IngestAuth::reason($rejected, $station->slug()),
            ],
        ];
    }
}
