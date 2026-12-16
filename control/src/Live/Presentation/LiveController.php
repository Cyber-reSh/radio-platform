<?php

declare(strict_types=1);

namespace App\Live\Presentation;

use App\Live\Application\LivePoller;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Application\StationAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final readonly class LiveController
{
    public function __construct(private StationAccess $access, private LivePoller $poller, private SettingsRegistry $settings)
    {
    }

    /**
     * Live-Stand eines Senders. `refresh_seconds` sagt der Oberfläche, wie oft sich ein neuer Abruf lohnt,
     * `stale_after_seconds`, ab welchem Alter sie den Stand als veraltet zeigt.
     */
    #[Route('/api/stations/{slug}/live', name: 'api_stations_live', methods: ['GET'])]
    public function __invoke(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);
        $snapshot = $this->poller->snapshot($station->slug());
        $streams = [];
        foreach ($station->streams() as $stream) {
            if ($stream->isEnabled()) {
                $template = $stream->template()->slug();
                $streams[] = ['template' => $template, 'name' => $stream->template()->name(), 'listeners' => $snapshot->listeners[$template] ?? 0];
            }
        }

        return new JsonResponse([
            'live' => $snapshot?->toArray(),
            'streams' => $streams,
            'refresh_seconds' => $this->settings->int('live.poll_interval_seconds'),
            'stale_after_seconds' => $this->settings->int('live.stale_after_seconds'),
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
