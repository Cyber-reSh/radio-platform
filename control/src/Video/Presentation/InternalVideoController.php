<?php

declare(strict_types=1);

namespace App\Video\Presentation;

use App\Shared\Application\ApiException;
use App\Stations\Domain\Station;
use App\Video\Application\TranscodePlan;
use App\Video\Application\VideoEvents;
use App\Video\Application\VideoIngest;
use App\Video\Domain\VideoChannel;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Was die Annahme von Video außer der Anmeldung braucht: den Kodierplan eines Kanals und den Weg für ihre Meldungen.
 * Anmeldung über INTERNAL_TOKEN_VIDEO.
 */
#[IsGranted('ROLE_VIDEO', message: 'Dieses Token gehört nicht zur Annahme von Video. Nutze INTERNAL_TOKEN_VIDEO.')]
final readonly class InternalVideoController
{
    /** Größte Meldung in Byte: Art, Kürzel und wenige Angaben zum Weg. */
    private const EVENT_MAX_BYTES = 4096;

    public function __construct(
        private EntityManagerInterface $em,
        private TranscodePlan $plan,
        private VideoEvents $events,
        private VideoIngest $ingest,
        private ClockInterface $clock,
    ) {
    }

    /** Argumente für ffmpeg, eines je Zeile: So reicht ein Shell-Skript sie ohne weitere Zerlegung durch. */
    #[Route('/api/internal/video/transcode/{slug}', name: 'api_internal_video_transcode', requirements: ['slug' => '[a-z0-9][a-z0-9-]*'], methods: ['GET'])]
    public function transcode(string $slug, Request $request): Response
    {
        $height = $request->query->get('height', '');
        if (preg_match('~^\d{1,4}$~', $height) !== 1 || (int) $height < TranscodePlan::MIN_HEIGHT || (int) $height > TranscodePlan::MAX_HEIGHT) {
            throw ApiException::invalid(sprintf('Der Kodierplan braucht in „height“ die Bildhöhe der Zuspielung in Zeilen, von %d bis %d. Die Annahme liest sie mit ffprobe aus dem ankommenden Bild.', TranscodePlan::MIN_HEIGHT, TranscodePlan::MAX_HEIGHT));
        }
        $audio = $request->query->get('audio', '');
        if ($audio !== '0' && $audio !== '1') {
            throw ApiException::invalid('Der Kodierplan braucht in „audio“ eine 1, wenn die Zuspielung Ton hat, sonst eine 0.');
        }
        $station = $this->em->getRepository(Station::class)->findOneBy(['slug' => $slug]);
        if (!$station instanceof Station) {
            throw ApiException::notFound(sprintf('Den Sender „%s“ gibt es nicht.', $slug));
        }
        $channel = $this->em->getRepository(VideoChannel::class)->findOneBy(['station' => $station]);
        if (!$channel instanceof VideoChannel || !$channel->isEnabled() || !$this->ingest->available()) {
            throw new ApiException(404, 'video_off', sprintf('Video ist für den Sender „%s“ ausgeschaltet. Einschalten lässt es sich in der Oberfläche des Senders unter „Video“.', $slug));
        }

        return new Response(implode("\n", $this->plan->arguments($channel, (int) $height, $audio === '1'))."\n", 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    #[Route('/api/internal/video/events', name: 'api_internal_video_events', methods: ['POST'])]
    public function event(Request $request): Response
    {
        $raw = $request->getContent();
        $body = \strlen($raw) > self::EVENT_MAX_BYTES ? null : json_decode($raw, true, 8);
        if (!\is_array($body) || !\is_string($body['type'] ?? null)) {
            throw ApiException::invalid(sprintf('Eine Meldung der Annahme ist ein JSON-Objekt bis %d Byte mit dem Feld „type“ und, außer bei „%s“, dem Feld „station“.', self::EVENT_MAX_BYTES, VideoEvents::INGEST_STARTED));
        }
        $data = $body['data'] ?? [];
        $this->events->handle(\is_string($body['station'] ?? null) ? $body['station'] : null, $body['type'], $this->clock->now(), \is_array($data) ? $data : []);

        return new Response(null, 204);
    }
}
