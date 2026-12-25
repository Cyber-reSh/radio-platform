<?php

declare(strict_types=1);

namespace App\Video\Presentation;

use App\Accounts\Domain\User;
use App\Shared\Application\ApiException;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\AuditRecorder;
use App\Shared\Infrastructure\Crypto;
use App\Shared\Presentation\DateRangeQuery;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use App\Video\Application\IngestAuth;
use App\Video\Application\VideoIngest;
use App\Video\Application\VideoLadder;
use App\Video\Application\ViewerStats;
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
        private ViewerStats $viewers,
        private SettingsRegistry $settings,
    ) {
    }

    /** Zuschauer im Zeitraum (`from`, `to` als JJJJ-MM-TT, Vorgabe laufender Monat), getrennt von der Hörerstatistik. */
    #[Route('/api/stations/{slug}/video/stats', name: 'api_stations_video_stats', methods: ['GET'])]
    public function stats(string $slug, Request $request): JsonResponse
    {
        $station = $this->access->view($slug);
        $range = DateRangeQuery::read($request, $this->clock->now(), $this->settings->int('stats.max_query_days'), 'stats.max_query_days');
        $id = $station->id()->toRfc4122();

        return new JsonResponse([
            'station' => $station->slug(),
            'from' => $range->from->format('Y-m-d'),
            'to' => $range->to->modify('-1 day')->format('Y-m-d'),
            'timezone' => date_default_timezone_get(),
            'definitions' => [
                'min_session_duration_seconds' => $this->settings->int('stats.min_session_duration'),
                'session_gap_seconds' => $this->settings->int('hls.session_gap_seconds'),
            ],
            'totals' => $this->viewers->totals($id, $range->from, $range->to),
            'qualities' => $this->viewers->qualities($id, $range->from, $range->to),
            'days' => $this->viewers->days($id, $range->from, $range->to),
        ]);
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
            // Wo Zuschauer das Bild sehen: die Hauptliste für eigene Player und die Seite zum Aufrufen und Einbetten.
            'watch_url' => $this->ingest->watchUrl($station->slug()),
            'page_url' => $this->ingest->pageUrl($station->slug()),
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
