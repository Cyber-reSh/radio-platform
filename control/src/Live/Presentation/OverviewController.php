<?php

declare(strict_types=1);

namespace App\Live\Presentation;

use App\Accounts\Domain\User;
use App\Alerts\Domain\AlertSent;
use App\Backup\Application\BackupMonitor;
use App\Live\Application\LivePoller;
use App\Live\Application\StationHealth;
use App\Recordings\Application\RecordingHealth;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\StationStream;
use App\Stats\Application\IngestHealth;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Leitstand: alle Sender des Kontos mit Live-Zustand, Hörern und letztem Alarm in einem Abruf.
 * Die Kopfzeile zählt daraus die Sender mit Störung.
 */
final readonly class OverviewController
{
    public function __construct(
        private StationAccess $access,
        private LivePoller $poller,
        private StationHealth $health,
        private EntityManagerInterface $em,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private BackupMonitor $backup,
        private IngestHealth $ingest,
        private RecordingHealth $recording,
    ) {
    }

    #[Route('/api/overview', name: 'api_overview', methods: ['GET'])]
    public function __invoke(#[CurrentUser] User $user): JsonResponse
    {
        $now = $this->clock->now();
        $stations = [];
        $totals = ['stations' => 0, 'enabled' => 0, 'disturbed' => 0, 'listeners' => 0];
        foreach ($this->access->visibleStations($user) as $station) {
            $snapshot = $this->poller->snapshot($station->slug());
            $health = $this->health->assess($station, $snapshot, $now);
            $alert = $this->em->getRepository(AlertSent::class)->findOneBy(['station' => $station], ['sentAt' => 'DESC']);

            $stations[] = [
                'slug' => $station->slug(),
                'name' => $station->name(),
                'enabled' => $station->isEnabled(),
                'streams' => \count(array_filter($station->streams(), static fn (StationStream $s): bool => $s->isEnabled())),
                'state' => $health['state'],
                'problems' => $health['problems'],
                'stale' => $health['stale'],
                'listeners_total' => $snapshot?->listenersTotal,
                'peak_today' => $snapshot?->peakToday,
                'source_connected' => $snapshot?->sourceConnected,
                'on_air' => $snapshot?->onAir,
                'encoder_state' => $snapshot?->encoderState,
                'current_title' => $snapshot?->currentTitle,
                'current_cover_url' => $snapshot?->currentCoverUrl,
                'updated_at' => $snapshot?->updatedAt?->format(\DATE_ATOM),
                'last_alert' => $alert instanceof AlertSent ? ['kind' => $alert->kind(), 'sent_at' => $alert->sentAt()->format(\DATE_ATOM)] : null,
            ];

            ++$totals['stations'];
            if ($station->isEnabled()) {
                ++$totals['enabled'];
                $totals['listeners'] += $snapshot->listenersTotal ?? 0;
            }
            if ($health['state'] === StationHealth::STATE_ERROR) {
                ++$totals['disturbed'];
            }
        }

        // Sicherung, Hörerdaten und Mitschnitt laufen für den ganzen Server, deshalb sehen nur Betreiber ihren Stand.
        $backup = $user->isOperator() ? $this->backup->report($now) : null;

        return new JsonResponse([
            'stations' => $stations,
            'totals' => $totals,
            'backup' => $backup === null ? null : ['state' => $backup->state, 'label' => $backup->label, 'message' => $backup->message],
            'ingest' => $user->isOperator() ? $this->ingest->report($now)->toArray() : null,
            'recording' => $user->isOperator() ? $this->recording->summary($now) : null,
            'refresh_seconds' => $this->settings->int('live.poll_interval_seconds'),
            'stale_after_seconds' => $this->settings->int('live.stale_after_seconds'),
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
