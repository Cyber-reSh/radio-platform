<?php

declare(strict_types=1);

namespace App\Sound\Presentation;

use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use App\Sound\Application\SoundAgent;
use App\Sound\Application\SoundAgentException;
use App\Sound\Application\SoundParameters;
use App\Sound\Application\SoundService;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use App\Stations\Infrastructure\StationVoter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Klang eines Senders: Das Team liest, Sender-Admin und Betrieb ändern und hören vor.
 */
final readonly class SoundController
{
    /** Aktionen des Vorhörens, wie das Skript sie kennt. */
    private const PREVIEW_ACTIONS = ['start', 'stop', 'status', 'original', 'processed'];

    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private SoundService $sound,
        private SoundAgent $agent,
        private AuditRecorder $audit,
        private SettingsRegistry $settings,
        private Security $security,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/stations/{slug}/sound', name: 'api_sound_show', methods: ['GET'])]
    public function show(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);
        $state = $this->sound->state($station, $this->canEdit($station));
        $this->em->flush();

        return new JsonResponse(['parameters' => SoundParameters::describe(), 'sound' => $state]);
    }

    #[Route('/api/stations/{slug}/sound/draft', name: 'api_sound_draft', methods: ['PUT'])]
    public function draft(string $slug, Request $request): JsonResponse
    {
        $station = $this->access->manage($slug);
        $input = JsonInput::of($request);
        $sound = $this->sound->soundOf($station);
        if ($input->has('preset')) {
            $preset = (string) $input->choice('preset', 'Voreinstellung', array_keys(SoundParameters::presets()));
            $values = SoundParameters::presets()[$preset]['values'];
        } else {
            $changes = $input->raw('values');
            if (!\is_array($changes) || $changes === [] || array_is_list($changes)) {
                throw ApiException::invalid('Schick entweder „preset“ mit dem Namen einer Voreinstellung oder „values“ mit den geänderten Reglern.');
            }
            $errors = SoundParameters::validate($changes, $sound->draft());
            if ($errors !== []) {
                throw ApiException::invalid(reset($errors), $errors);
            }
            /** @var array<string, float|bool> $values */
            $values = array_replace($sound->draft(), array_map(static fn (mixed $v): float|bool => \is_bool($v) ? $v : (float) $v, $changes));
        }
        $sound->setDraft($values, $this->clock->now());
        $this->em->flush();

        return $this->respond($station);
    }

    #[Route('/api/stations/{slug}/sound/apply', name: 'api_sound_apply', methods: ['POST'])]
    public function apply(string $slug, #[CurrentUser] User $actor): JsonResponse
    {
        $station = $this->access->manage($slug);
        $sound = $this->sound->soundOf($station);
        $changed = array_keys(array_filter($sound->draft(), static fn (float|bool $v, string $k): bool => $sound->onAir()[$k] !== $v, \ARRAY_FILTER_USE_BOTH));
        $sound->apply($actor->name(), $this->clock->now());
        $this->audit->record($actor, 'sound.applied', 'station', $station->slug(), ['preset' => $sound->onAirPreset(), 'changed' => $changed]);
        $this->em->flush();

        return $this->respond($station);
    }

    #[Route('/api/stations/{slug}/sound/discard', name: 'api_sound_discard', methods: ['POST'])]
    public function discard(string $slug): JsonResponse
    {
        $station = $this->access->manage($slug);
        $this->sound->soundOf($station)->discard($this->clock->now());
        $this->em->flush();

        return $this->respond($station);
    }

    #[Route('/api/stations/{slug}/sound/meters', name: 'api_sound_meters', methods: ['GET'])]
    public function meters(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);
        try {
            return new JsonResponse(['meters' => $this->agent->meters($station)]);
        } catch (SoundAgentException $e) {
            throw $e->toApi();
        }
    }

    #[Route('/api/stations/{slug}/sound/preview', name: 'api_sound_preview', methods: ['POST'])]
    public function preview(string $slug, Request $request): JsonResponse
    {
        $station = $this->access->manage($slug);
        $action = (string) JsonInput::of($request)->choice('action', 'Aktion', self::PREVIEW_ACTIONS);
        try {
            return new JsonResponse(['preview' => $this->agent->preview($station, $action)]);
        } catch (SoundAgentException $e) {
            throw $e->toApi();
        }
    }

    #[Route('/api/stations/{slug}/sound/preview/stream', name: 'api_sound_preview_stream', methods: ['GET'])]
    public function previewStream(string $slug): StreamedResponse
    {
        $station = $this->access->manage($slug);
        $maxSeconds = $this->settings->int('sound.preview_max_seconds');
        // Erst den Zustand fragen: So kommt ein Fehler als lesbare Meldung statt als abgebrochener Stream.
        try {
            $state = $this->agent->preview($station, 'status');
        } catch (SoundAgentException $e) {
            throw $e->toApi();
        }
        if (($state['active'] ?? false) !== true) {
            throw ApiException::conflict('preview_not_running', 'Das Vorhören läuft gerade nicht. Starte es mit „Vorhören“ und öffne den Stream danach.');
        }
        $agent = $this->agent;

        return new StreamedResponse(static function () use ($agent, $station, $maxSeconds): void {
            try {
                foreach ($agent->previewStream($station, $maxSeconds) as $chunk) {
                    echo $chunk;
                    flush();
                    if (connection_aborted() === 1) {
                        return;
                    }
                }
            } catch (SoundAgentException) {
                // Der Kopf ist schon raus; der Player meldet das Ende des Streams.
            }
        }, 200, [
            'Content-Type' => 'audio/mpeg',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function respond(Station $station): JsonResponse
    {
        $notice = $this->sound->push($station);
        $state = $this->sound->state($station, true);

        return new JsonResponse(['sound' => $state, 'notice' => $notice]);
    }

    private function canEdit(Station $station): bool
    {
        return $this->security->isGranted(StationVoter::MANAGE, $station);
    }
}
