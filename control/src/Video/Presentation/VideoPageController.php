<?php

declare(strict_types=1);

namespace App\Video\Presentation;

use App\Player\Application\PlayerHosts;
use App\Player\Application\PlayerScript;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Video\Application\VideoIngest;
use App\Video\Domain\VideoChannel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Öffentliche Seite mit dem Bild eines Senders auf seiner Hörer-Adresse (`<kürzel>.OUT_DOMAIN/player/video`) oder einer
 * geprüften eigenen Domain, zum Aufrufen und zum Einbetten in fremde Seiten. Setzt keine Cookies.
 */
final readonly class VideoPageController
{
    /** Verbreitungsweg in der Statistik, wenn die Adresse keinen gültigen nennt. */
    private const DEFAULT_SOURCE = 'web';
    private const SOURCE_PATTERN = '~^[a-z0-9][a-z0-9_-]{0,39}$~';
    private const OFF = 'Dieser Sender zeigt kein Bild. Frag beim Sender nach, ob und wann er überträgt.';

    public function __construct(
        private EntityManagerInterface $em,
        private PlayerHosts $hosts,
        private PlayerScript $script,
        private VideoIngest $ingest,
        private SettingsRegistry $settings,
    ) {
    }

    #[Route('/player/video', name: 'video_page', methods: ['GET'], priority: 10)]
    public function page(Request $request): Response
    {
        $station = $this->hosts->station($request->getHost())
            ?? throw new ApiException(404, 'station_not_found', 'Unter dieser Adresse gibt es keinen Sender. Prüfe die Adresse der Seite.');
        $e = static fn (string $v): string => htmlspecialchars($v, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $channel = $this->em->getRepository(VideoChannel::class)->findOneBy(['station' => $station]);
        $integrity = $this->script->hlsIntegrity();
        $head = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<title>'.$e($station->name()).' · Live-Bild</title>'
            .'<style>html,body{margin:0;height:100%;background:#111;color:#f2f0eb;font:16px/1.5 system-ui,sans-serif}'
            .'main{position:relative;height:100%;display:flex;align-items:center;justify-content:center}'
            .'video{width:100%;height:100%;object-fit:contain;background:#000}'
            .'p{margin:0;padding:24px;max-width:34rem;text-align:center}[hidden]{display:none}</style></head><body>';
        if (!$channel instanceof VideoChannel || !$channel->isEnabled() || !$this->ingest->available() || $integrity === null) {
            return $this->html($head.'<main><p>'.$e(self::OFF).'</p></main></body></html>', 404, 'no-store');
        }
        $source = mb_strtolower($request->query->getString('src'));
        $base = 'https://'.mb_strtolower($request->getHost());
        $html = $head.'<main id="stage" data-source="'.$e($base.'/'.VideoIngest::MASTER_PATH.'?src='.(preg_match(self::SOURCE_PATTERN, $source) === 1 ? $source : self::DEFAULT_SOURCE)).'"'
            .' data-hls-script="'.$e($base.'/player/hls-'.$this->script->version().'.js').'" data-hls-integrity="'.$e($integrity).'"'
            .' data-retry-seconds="'.$this->settings->int('video.page_retry_seconds').'"'
            .' data-native-vendors="'.$e(implode('|', $this->settings->list('video.page_native_vendors'))).'">'
            .'<video controls playsinline muted autoplay aria-label="'.$e('Live-Bild von '.$station->name()).'"></video><p role="status" hidden></p></main>'
            .'<noscript><p>Für das Bild braucht dein Browser JavaScript.</p></noscript>'
            .'<script src="/player/video-'.$e($this->script->version()).'.js" defer></script></body></html>';

        return $this->html($html, 200, 'public, max-age='.$this->settings->int('player.json_cache_seconds'));
    }

    #[Route('/player/video-{version}.js', name: 'video_page_script', requirements: ['version' => '[0-9a-z.]+'], methods: ['GET'], priority: 10)]
    public function script(string $version): Response
    {
        $headers = ['Content-Type' => 'text/javascript; charset=utf-8', 'X-Content-Type-Options' => 'nosniff', 'Access-Control-Allow-Origin' => '*', 'Cross-Origin-Resource-Policy' => 'cross-origin'];
        if ($version !== $this->script->version()) {
            $message = \sprintf('Video: Das Skript in Version %s gibt es hier nicht mehr (aktuell: %s). Lade die Seite neu.', $version, $this->script->version());

            return new Response(\sprintf("console.error(%s);\n", json_encode($message, \JSON_UNESCAPED_UNICODE)), 404, $headers + ['Cache-Control' => 'no-store']);
        }
        $contents = $this->script->videoContents();
        if ($contents === null) {
            return new Response("console.error(\"Video: Das Skript der Seite fehlt auf dem Server. Der Betrieb muss das Frontend neu bauen (npm run build).\");\n", 503, $headers + ['Cache-Control' => 'no-store']);
        }

        return new Response($contents, 200, $headers + ['Cache-Control' => 'public, max-age=31536000, immutable']);
    }

    private function html(string $html, int $status, string $cacheControl): Response
    {
        return new Response($html, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => $cacheControl,
            'Content-Security-Policy' => "default-src 'self'; img-src * data:; media-src * blob:; connect-src 'self' https:; style-src 'self' 'unsafe-inline'; worker-src 'self' blob:; frame-ancestors *",
        ]);
    }
}
