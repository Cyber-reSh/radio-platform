<?php

declare(strict_types=1);

namespace App\Live\Presentation;

use App\Encoder\Domain\TrackPlay;
use App\Live\Application\LivePoller;
use App\Live\Application\LiveSnapshot;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Statusseiten im alten Format von Shoutcast und Icecast, für Player, Verzeichnisse und Webseiten der Sender.
 * Der Verteiler leitet `/7.html`, `/currentsong`, `/status-json.xsl` und `/played.html` hierher.
 */
final readonly class StatusController
{
    public function __construct(
        private EntityManagerInterface $em,
        private LivePoller $poller,
        private SettingsRegistry $settings,
        private PlatformConfig $platform,
    ) {
    }

    #[Route('/status/{slug}/{format}', name: 'status_page', requirements: ['slug' => '[a-z0-9-]+', 'format' => 'shoutcast-7|shoutcast-stats|currentsong|icecast-json|played-html'], methods: ['GET'])]
    public function __invoke(string $slug, string $format, Request $request): Response
    {
        $station = $this->em->getRepository(Station::class)->findOneBy(['slug' => $slug]);
        if (!$station instanceof Station || !$station->isEnabled()) {
            throw ApiException::notFound('Diesen Sender gibt es hier nicht. Prüfe die Adresse oder frag beim Sender nach.');
        }
        $snapshot = $this->poller->snapshot($station->slug());
        $requested = $request->query->getString('stream');
        $stream = $this->selectStream($station, $requested);

        $response = match ($format) {
            'shoutcast-7' => $this->shoutcast7($station, $snapshot, $stream, $requested !== ''),
            'shoutcast-stats' => $this->shoutcastStats($station, $snapshot, $stream, $requested !== '', $request->query->getString('json') === '1'),
            'currentsong' => new Response(($this->currentTitle($station, $snapshot) ?? '')."\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']),
            'icecast-json' => $this->icecastJson($station, $snapshot),
            default => $this->playedHtml($station),
        };
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Access-Control-Allow-Origin', '*');

        return $response;
    }

    /** Gewünschter Stream (`?stream=`), sonst MP3, sonst der mit der höchsten Bitrate. */
    private function selectStream(Station $station, string $requested): ?StationStream
    {
        $enabled = array_values(array_filter($station->streams(), static fn (StationStream $s): bool => $s->isEnabled()));
        foreach ($enabled as $stream) {
            if ($requested !== '' && $stream->template()->slug() === $requested) {
                return $stream;
            }
        }
        if ($requested !== '') {
            throw ApiException::notFound(\sprintf('Den Stream „%s“ gibt es bei diesem Sender nicht. Lass ?stream= weg oder nimm einen Namen wie mp3.', $requested));
        }
        usort($enabled, static fn (StationStream $a, StationStream $b): int => [$b->template()->codec() === 'mp3', $b->effectiveBitrate()] <=> [$a->template()->codec() === 'mp3', $a->effectiveBitrate()]);

        return $enabled[0] ?? null;
    }

    /** Mit ?stream= zählt nur dieser Stream, sonst alle Streams des Senders zusammen. */
    private function shoutcast7(Station $station, ?LiveSnapshot $snapshot, ?StationStream $stream, bool $single): Response
    {
        $current = $single && $stream !== null ? ($snapshot->listeners[$stream->template()->slug()] ?? 0) : ($snapshot->listenersTotal ?? 0);
        $fields = [
            $current,
            ($snapshot->sourceConnected ?? false) ? 1 : 0,
            $snapshot->peakToday ?? 0,
            $this->settings->int('status.max_listeners'),
            $current,
            $stream?->effectiveBitrate() ?? 0,
            htmlspecialchars($this->currentTitle($station, $snapshot) ?? '', \ENT_QUOTES | \ENT_HTML5, 'UTF-8'),
        ];

        return new Response('<html><body>'.implode(',', $fields).'</body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * Statusseite `/stats` von Shoutcast DNAS 2 (XML, mit `?json=1` als JSON). Player, Webseiten und Verzeichnisse
     * lesen daraus Hörerzahl, Titel und Format.
     */
    private function shoutcastStats(Station $station, ?LiveSnapshot $snapshot, ?StationStream $stream, bool $single, bool $json): Response
    {
        $current = $single && $stream !== null ? ($snapshot->listeners[$stream->template()->slug()] ?? 0) : ($snapshot->listenersTotal ?? 0);
        $fields = [
            'CURRENTLISTENERS' => $current,
            'PEAKLISTENERS' => $snapshot->peakToday ?? 0,
            'MAXLISTENERS' => $this->settings->int('status.max_listeners'),
            'UNIQUELISTENERS' => $current,
            'AVERAGETIME' => 0,
            'SERVERGENRE' => '',
            'SERVERURL' => 'https://'.$this->platform->outHostFor($station->slug()),
            'SERVERTITLE' => $station->name(),
            'SONGTITLE' => $this->currentTitle($station, $snapshot) ?? '',
            'STREAMHITS' => 0,
            'STREAMSTATUS' => ($snapshot->sourceConnected ?? false) ? 1 : 0,
            'BACKUPSTATUS' => 0,
            'STREAMLISTED' => 0,
            'STREAMPATH' => $stream === null ? '/' : '/'.$stream->template()->slug(),
            'STREAMUPTIME' => 0,
            'BITRATE' => $stream?->effectiveBitrate() ?? 0,
            'CONTENT' => $stream?->template()->contentType() ?? 'audio/mpeg',
            'VERSION' => 'radio-platform',
        ];
        if ($json) {
            return new JsonResponse(array_change_key_case($fields, \CASE_LOWER), 200, ['Content-Type' => 'application/json; charset=utf-8']);
        }
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes" ?><SHOUTCASTSERVER>';
        foreach ($fields as $name => $value) {
            $xml .= \sprintf('<%1$s>%2$s</%1$s>', $name, htmlspecialchars((string) $value, \ENT_XML1 | \ENT_QUOTES, 'UTF-8'));
        }

        return new Response($xml.'</SHOUTCASTSERVER>', 200, ['Content-Type' => 'text/xml; charset=utf-8']);
    }

    private function icecastJson(Station $station, ?LiveSnapshot $snapshot): JsonResponse
    {
        $title = $this->currentTitle($station, $snapshot);
        $sources = [];
        foreach ($station->streams() as $stream) {
            if (!$stream->isEnabled()) {
                continue;
            }
            $slug = $stream->template()->slug();
            $sources[] = [
                'listenurl' => $this->platform->streamUrl($station->slug(), $slug),
                'listeners' => $snapshot->listeners[$slug] ?? 0,
                'server_name' => $station->name(),
                'server_type' => $stream->template()->contentType(),
                'bitrate' => $stream->effectiveBitrate(),
                'title' => $title,
            ];
        }

        return new JsonResponse([
            'icestats' => [
                'host' => $this->platform->platformHost,
                'server_id' => 'radio-platform',
                'listeners_total' => $snapshot->listenersTotal ?? 0,
                'listener_peak_today' => $snapshot->peakToday ?? 0,
                'source_connected' => $snapshot->sourceConnected ?? false,
                'source' => $sources,
            ],
        ], 200, ['Content-Type' => 'application/json; charset=utf-8'], false);
    }

    private function playedHtml(Station $station): Response
    {
        /** @var list<TrackPlay> $plays */
        $plays = $this->em->createQueryBuilder()
            ->select('p')->from(TrackPlay::class, 'p')
            ->where('p.station = :station')->setParameter('station', $station->id(), 'uuid')
            ->orderBy('p.startedAt', \SortDirection::Descending)
            ->setMaxResults($this->settings->int('status.played_history_size'))
            ->getQuery()->getResult();
        $zone = new \DateTimeZone(date_default_timezone_get());
        $rows = '';
        foreach ($plays as $play) {
            $rows .= \sprintf('<tr><td>%s</td><td>%s</td></tr>', $play->startedAt()->setTimezone($zone)->format('H:i:s'), htmlspecialchars($play->display(), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
        }
        $name = htmlspecialchars($station->name(), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $html = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><title>'.$name.': zuletzt gespielt</title></head><body>'
            .'<table><thead><tr><th>Gespielt um</th><th>Titel</th></tr></thead><tbody>'.$rows.'</tbody></table></body></html>';

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    private function currentTitle(Station $station, ?LiveSnapshot $snapshot): ?string
    {
        if ($snapshot !== null) {
            return $snapshot->currentTitle;
        }
        $play = $this->em->getRepository(TrackPlay::class)->findOneBy(['station' => $station, 'endedAt' => null], ['startedAt' => 'DESC']);

        return $play instanceof TrackPlay ? $play->display() : null;
    }
}
