<?php

declare(strict_types=1);

namespace App\Stats\Presentation;

use App\Accounts\Domain\User;
use App\Shared\Application\AuditRecorder;
use App\Stations\Application\StationAccess;
use App\Stats\Application\IngestBatches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Neuer Versuch für Lieferungen des Zugriffsprotokolls, deren Verarbeitung gescheitert ist. */
final readonly class IngestRetryController
{
    public function __construct(
        private StationAccess $access,
        private IngestBatches $batches,
        private AuditRecorder $audit,
        private EntityManagerInterface $em,
    ) {
    }

    #[Route('/api/stats/ingest/retry', name: 'api_stats_ingest_retry', methods: ['POST'])]
    public function __invoke(#[CurrentUser] User $user): JsonResponse
    {
        $this->access->requireOperator();
        $queued = $this->batches->retry();
        if ($queued > 0) {
            $this->audit->record($user, 'ingest.retried', 'ingest', null, ['queued' => $queued]);
            $this->em->flush();
        }

        return new JsonResponse(['queued' => $queued]);
    }
}
