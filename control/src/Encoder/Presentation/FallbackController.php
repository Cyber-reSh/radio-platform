<?php

declare(strict_types=1);

namespace App\Encoder\Presentation;

use App\Accounts\Domain\User;
use App\Encoder\Application\FallbackFileProcessor;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Stations\Application\StationAccess;
use App\Stations\Presentation\StationPresenter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Ersatzdatei eines Senders: läuft, wenn die Quelle fehlt oder nur Stille sendet.
 */
final readonly class FallbackController
{
    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private FallbackFileProcessor $processor,
        private StationPresenter $presenter,
        private AuditRecorder $audit,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/stations/{slug}/fallback', name: 'api_stations_fallback_upload', methods: ['POST'])]
    public function upload(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            throw ApiException::invalid('Es kam keine Datei an. Wähle eine Audiodatei aus und lade sie im Feld „file“ hoch.', ['file' => 'Datei fehlt.']);
        }
        $this->processor->process($station, $file);
        $name = mb_substr(basename($file->getClientOriginalName()), 0, 255);
        $station->recordFallback($name !== '' ? $name : 'ersatz', $this->clock->now());
        $this->audit->record($user, 'station.fallback_uploaded', 'station', $station->slug(), ['name' => $name, 'bytes' => $file->getSize()]);
        $this->em->flush();

        return new JsonResponse($this->presenter->detail($station) + [
            'message' => sprintf('Das Ersatzprogramm ist gespeichert. Der Encoder nimmt sie spätestens nach %d Sekunden.', $this->settings->int('encoder.fallback_reload_seconds')),
        ]);
    }

    #[Route('/api/stations/{slug}/fallback', name: 'api_stations_fallback_delete', methods: ['DELETE'])]
    public function remove(string $slug, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $this->processor->remove($station);
        $station->recordFallback(null, null);
        $this->audit->record($user, 'station.fallback_removed', 'station', $station->slug());
        $this->em->flush();

        return new JsonResponse($this->presenter->detail($station) + [
            'message' => 'Das Ersatzprogramm ist entfernt. Fällt die Zuspielung aus, läuft jetzt Stille.',
        ]);
    }
}
