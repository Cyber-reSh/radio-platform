<?php

declare(strict_types=1);

namespace App\Encoder\Presentation;

use App\Encoder\Application\EventHandler;
use App\Encoder\Application\ScriptRenderer;
use App\Encoder\Application\StandbyPlan;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Sound\Application\SoundPayload;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Schnittstelle für den encoder-agent und Liquidsoap. Anmeldung über INTERNAL_TOKEN_ENCODER.
 */
#[IsGranted('ROLE_ENCODER', message: 'Dieses Token gehört nicht zum Encoder. Nutze INTERNAL_TOKEN_ENCODER.')]
final readonly class InternalEncoderController
{
    /** Größte Meldung in Byte. Kopfzeilen und Titel passen weit darunter. */
    private const EVENT_MAX_BYTES = 65536;

    public function __construct(
        private EntityManagerInterface $em,
        private ScriptRenderer $renderer,
        private EventHandler $events,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private SoundPayload $sound,
        private StandbyPlan $standby,
    ) {
    }

    #[Route('/api/internal/encoder/scripts', name: 'api_internal_encoder_scripts', methods: ['GET'])]
    public function scripts(): JsonResponse
    {
        /** @var list<Station> $stations */
        $stations = $this->em->getRepository(Station::class)->findBy(['enabled' => true], ['slug' => 'ASC']);
        $scripts = [];
        foreach ($stations as $station) {
            $script = $this->renderer->render($station);
            // Die Klangwerte stehen neben dem Skript: Der Agent schickt sie über den Steuer-Socket, ohne Neustart.
            $scripts[] = ['station' => $station->slug(), 'hash' => ScriptRenderer::hash($script), 'script' => $script, 'sound' => $this->sound->forStation($station)];
        }

        // Direkt kodieren: setEncodingOptions kodiert über json_decode neu und macht aus 0.0 wieder 0.
        return JsonResponse::fromJsonString(json_encode(['scripts' => $scripts, 'standby' => $this->standby->payload($stations)], SoundPayload::JSON_FLAGS | \JSON_THROW_ON_ERROR));
    }

    #[Route('/api/internal/encoder/events', name: 'api_internal_encoder_events', methods: ['POST'])]
    public function event(Request $request): Response
    {
        $raw = $request->getContent();
        if (\strlen($raw) > self::EVENT_MAX_BYTES) {
            throw new ApiException(413, 'event_too_large', sprintf('Die Meldung ist größer als %d Byte. Der Encoder sollte nur Kopfzeilen und Titel schicken.', self::EVENT_MAX_BYTES));
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            // Ältere Sendeprogramme schicken Titel in Latin-1; Liquidsoap reicht sie dann so weiter.
            $charset = $this->settings->string('encoder.icy_metadata_charset');
            $converted = iconv($charset === 'UTF-8' ? 'Windows-1252' : $charset, 'UTF-8//IGNORE', $raw);
            $raw = $converted === false ? '' : $converted;
        }
        try {
            $body = json_decode($raw, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiException(400, 'invalid_json', 'Die Meldung des Encoders ist kein gültiges JSON. Prüfe die Liquidsoap-Version und das Skript.');
        }
        if (!\is_array($body) || !\is_string($body['station'] ?? null) || !\is_string($body['type'] ?? null)) {
            throw ApiException::invalid('Eine Meldung braucht die Felder „station“ und „type“.');
        }
        $data = $body['data'] ?? [];
        $this->events->handle($body['station'], $body['type'], $this->time($body['at'] ?? null), \is_array($data) ? $data : []);

        return new Response(null, 204);
    }

    /** Zeitpunkt als Sekunden seit 1970 (so schickt ihn Liquidsoap) oder ISO-8601; sonst gilt jetzt. */
    private function time(mixed $at): \DateTimeImmutable
    {
        $now = $this->clock->now();
        if (\is_int($at) || \is_float($at)) {
            $parsed = \DateTimeImmutable::createFromFormat('U.u', number_format((float) $at, 6, '.', ''));
        } elseif (\is_string($at)) {
            try {
                $parsed = new \DateTimeImmutable($at);
            } catch (\Exception) {
                $parsed = false;
            }
        } else {
            $parsed = false;
        }
        if ($parsed === false) {
            return $now;
        }

        // Uhren der Encoder dürfen nicht in die Zukunft schreiben.
        return $parsed > $now ? $now : $parsed;
    }
}
