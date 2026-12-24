<?php

declare(strict_types=1);

namespace App\Player\Presentation;

use App\Player\Application\NowPlaying;
use App\Player\Application\PlayerHosts;
use App\Player\Application\PlayerScript;
use App\Player\Application\PlayerTargets;
use App\Player\Domain\PlayerWidget;
use App\Reports\Domain\StationBranding;
use App\Reports\Presentation\ReportController;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Öffentliche Pfade des Players auf der Hörer-Adresse eines Senders (`<kürzel>.OUT_DOMAIN`) oder einer geprüften
 * eigenen Domain. Alle Antworten erlauben fremde Seiten (CORS), setzen keine Cookies und sind kurz zwischenspeicherbar.
 */
final readonly class PublicPlayerController
{
    private const NOT_FOUND = 'Diesen Player gibt es nicht mehr. Bitte den Einbettungscode im Baukasten neu kopieren.';

    public function __construct(
        private EntityManagerInterface $em,
        private PlayerHosts $hosts,
        private PlayerScript $script,
        private PlayerTargets $targets,
        private NowPlaying $nowPlaying,
        private SettingsRegistry $settings,
        private CacheItemPoolInterface $cache,
    ) {
    }

    #[Route('/player.js', name: 'player_script', methods: ['GET'])]
    public function script(): Response
    {
        return $this->scriptResponse('public, max-age='.$this->settings->int('player.script_cache_seconds'));
    }

    #[Route('/player-{version}.js', name: 'player_script_pinned', requirements: ['version' => '[0-9a-z.]+'], methods: ['GET'])]
    public function pinnedScript(string $version): Response
    {
        if ($version !== $this->script->version()) {
            return self::cors(new Response(\sprintf("console.error(%s);\n", json_encode(\sprintf('Radio-Player: Die Version %s gibt es hier nicht mehr. Kopiere den Einbettungscode im Baukasten neu (aktuell: %s).', $version, $this->script->version()), \JSON_UNESCAPED_UNICODE)), 404, ['Content-Type' => 'text/javascript; charset=utf-8']));
        }

        return $this->scriptResponse('public, max-age=31536000, immutable');
    }

    #[Route('/player/logo', name: 'player_logo', methods: ['GET'], priority: 10)]
    public function logo(Request $request): Response
    {
        $station = $this->station($request);
        $response = ReportController::logoResponse($this->em->getRepository(StationBranding::class)->findOneBy(['station' => $station]));
        $response->headers->set('Cache-Control', 'public, max-age=300');

        return self::cors($response);
    }

    #[Route('/player/{id}.json', name: 'player_config', methods: ['GET'])]
    public function config(string $id, Request $request): JsonResponse
    {
        $station = $this->station($request);
        $player = $this->player($station, $id);
        // Domain und Streams, die gerade erreichbar sind; die gespeicherte Wahl gilt wieder, sobald sie es ist.
        $host = $this->targets->host($station, $player->options());
        $base = $this->hosts->baseUrl($station, $host);
        $streams = [];
        foreach ($this->targets->streams($station, $player->options()) as $stream) {
            $slug = $stream->template()->slug();
            $streams[$slug] = ['url' => $base.'/'.$slug.'?src='.rawurlencode($player->src()), 'type' => $stream->template()->contentType()];
        }
        $slugs = array_keys($streams);
        $options = ['host' => $host, 'stream' => $slugs[0] ?? null, 'fallback_stream' => $slugs[1] ?? null] + $player->options();
        $branding = $this->em->getRepository(StationBranding::class)->findOneBy(['station' => $station]);

        return $this->json([
            'id' => $player->id()->toRfc4122(),
            'version' => $this->script->version(),
            'base_url' => $base,
            'popup_url' => $base.'/player/'.$player->id()->toRfc4122(),
            'now_playing_url' => $base.'/now-playing.json?player='.$player->id()->toRfc4122(),
            'levels_url' => $base.'/now-playing/levels.json',
            'station' => ['name' => $station->name(), 'logo_url' => $branding?->logo() !== null ? $base.'/player/logo' : null],
            'options' => $options,
            'streams' => $streams === [] ? new \stdClass() : $streams,
            'timing' => [
                'poll_seconds' => $this->settings->int('player.poll_seconds'),
                'retry_delays' => array_map('intval', $this->settings->list('player.retry_delays')),
                'decode_retries' => $this->settings->int('player.decode_retries'),
                'meter_probe_ms' => $this->settings->int('player.meter_probe_ms'),
                'levels_poll_ms' => $this->settings->int('player.levels_poll_ms'),
            ],
        ]);
    }

    #[Route('/player/{id}', name: 'player_popup', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['GET'])]
    public function popup(string $id, Request $request): Response
    {
        $station = $this->station($request);
        $player = $this->player($station, $id);
        $e = static fn (string $v): string => htmlspecialchars($v, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $html = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<title>'.$e($station->name()).' · Radio hören</title>'
            .'<style>html,body{margin:0;min-height:100%;background:#161618}</style></head><body>'
            .'<radio-player data-player="'.$e($player->id()->toRfc4122()).'" data-form="popup"></radio-player>'
            .'<noscript><p style="color:#fff;font-family:system-ui;padding:24px">Für den Player braucht dein Browser JavaScript.</p></noscript>'
            .'<script src="/player-'.$e($this->script->version()).'.js" defer></script></body></html>';

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'public, max-age='.$this->settings->int('player.json_cache_seconds'),
            'Content-Security-Policy' => "default-src 'self'; img-src * data:; media-src *; connect-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors *",
        ]);
    }

    #[Route('/now-playing.json', name: 'player_now_playing', methods: ['GET'])]
    public function nowPlaying(Request $request): JsonResponse
    {
        $station = $this->station($request);
        $playerId = $request->query->getString('player');
        $player = $playerId !== '' ? $this->player($station, $playerId) : null;
        $options = $player?->options() ?? [];
        $length = (int) ($options['history_length'] ?? min(5, $this->settings->int('player.history_max')));
        $listeners = (bool) ($options['listeners'] ?? false);

        // Viele Hörer fragen gleichzeitig: dieselbe Antwort je Sender, Zuschnitt und Domain kurz zwischenspeichern.
        $host = \is_string($options['host'] ?? null) ? $options['host'] : '';
        $ttl = $this->settings->int('player.json_cache_seconds');
        $item = $this->cache->getItem(\sprintf('player_now_%s_%d_%d_%s', $station->slug(), $length, (int) $listeners, sha1($host)));
        $staleMs = $this->settings->int('player.json_stale_seconds') * 1000;
        if ($ttl > 0 && $item->isHit() && \is_array($data = $item->get())) {
            return self::edgeCached($this->json($data), $ttl * 1000, $staleMs);
        }
        $data = $this->nowPlaying->for($station, $length, $listeners);
        $base = $this->hosts->baseUrl($station, $this->targets->host($station, $options));
        $data['station']['logo_url'] = $data['station']['has_logo'] ? $base.'/player/logo' : null;
        unset($data['station']['has_logo']);
        if ($ttl > 0) {
            $this->cache->save($item->set($data)->expiresAfter($ttl));
        }

        return self::edgeCached($this->json($data), $ttl * 1000, $staleMs);
    }

    #[Route('/now-playing/levels.json', name: 'player_levels', methods: ['GET'])]
    public function levels(Request $request): JsonResponse
    {
        $response = self::cors(new JsonResponse($this->nowPlaying->levels($this->station($request))));
        $response->headers->set('Cache-Control', 'no-store');

        // Eingefrorene Pegel wären falsch: Bei einem Ausfall gilt für sie kein letzter Stand.
        return self::edgeCached($response, $this->settings->int('player.levels_cache_ms'));
    }

    private function station(Request $request): Station
    {
        return $this->hosts->station($request->getHost())
            ?? throw new ApiException(404, 'station_not_found', 'Unter dieser Adresse gibt es keinen Sender. Prüfe die Adresse im Einbettungscode.');
    }

    private function player(Station $station, string $id): PlayerWidget
    {
        $player = Uuid::isValid($id) ? $this->em->getRepository(PlayerWidget::class)->findOneBy(['station' => $station, 'id' => Uuid::fromString($id)]) : null;
        if (!$player instanceof PlayerWidget || !$player->isEnabled()) {
            throw new ApiException(404, 'player_not_found', self::NOT_FOUND);
        }

        return $player;
    }

    /** @param array<string, mixed> $data */
    private function json(array $data): JsonResponse
    {
        $response = new JsonResponse($data, 200, ['Cache-Control' => 'public, max-age='.$this->settings->int('player.json_cache_seconds')]);
        $response->setEncodingOptions(\JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

        return self::cors($response);
    }

    /**
     * Nennt dem Verteiler, wie lange er diese Antwort für alle Hörer bereithält und wie lange sie bei einem Ausfall
     * von control weiter gilt (Kopfzeile X-Edge-Cache). Der Verteiler fragt dann je Sender einmal je Frist, gleich
     * wie viele Player laufen. Ohne Frist fragt er jedes Mal.
     */
    private static function edgeCached(JsonResponse $response, int $ttlMs, ?int $staleMs = null): JsonResponse
    {
        if ($ttlMs > 0) {
            $response->headers->set('X-Edge-Cache', 'ttl-ms='.$ttlMs.($staleMs !== null ? ', stale-ms='.$staleMs : ''));
        }

        return $response;
    }

    private function scriptResponse(string $cacheControl): Response
    {
        $contents = $this->script->contents();
        if ($contents === null) {
            return self::cors(new Response("console.error(\"Radio-Player: Die Player-Datei fehlt auf dem Server. Der Betrieb muss das Frontend neu bauen (npm run build).\");\n", 503, ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'no-store']));
        }

        return self::cors(new Response($contents, 200, ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => $cacheControl, 'X-Content-Type-Options' => 'nosniff']));
    }

    /**
     * @template T of Response
     *
     * @param T $response
     *
     * @return T
     */
    private static function cors(Response $response): Response
    {
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Cross-Origin-Resource-Policy', 'cross-origin');

        return $response;
    }
}
