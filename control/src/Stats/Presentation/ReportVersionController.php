<?php

declare(strict_types=1);

namespace App\Stats\Presentation;

use App\Accounts\Domain\User;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stats\Application\PeriodCloser;
use App\Stats\Domain\ReportVersion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Fassungen abgeschlossener Monate: ansehen für das Team, neue Fassung nur für den Betrieb.
 */
final readonly class ReportVersionController
{
    public function __construct(
        private StationAccess $access,
        private PeriodCloser $closer,
        private AuditRecorder $audit,
        private EntityManagerInterface $em,
    ) {
    }

    #[Route('/api/stations/{slug}/stats/versions', name: 'api_stats_versions', methods: ['GET'])]
    public function list(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);

        return new JsonResponse([
            'closed_until' => $this->closer->latestClosable(),
            'versions' => array_map(fn (ReportVersion $v): array => $v->summary() + [
                'late_data' => !$v->isSuperseded() && $this->closer->hasLateData($v),
            ], $this->closer->versions($station)),
        ]);
    }

    #[Route('/api/stations/{slug}/stats/versions/{period}', name: 'api_stats_version_show', requirements: ['period' => '\d{4}-\d{2}'], methods: ['GET'])]
    public function show(string $slug, string $period, Request $request): JsonResponse
    {
        $station = $this->access->view($slug);
        $number = $request->query->getInt('version');
        foreach ($this->closer->versions($station) as $version) {
            if ($version->period() === $period && ($number === 0 ? !$version->isSuperseded() : $version->version() === $number)) {
                return new JsonResponse($version->summary() + [
                    'late_data' => !$version->isSuperseded() && $this->closer->hasLateData($version),
                    'figures' => $version->figures(),
                ]);
            }
        }

        throw ApiException::notFound($number === 0
            ? \sprintf('Für %s gibt es noch keine Fassung. Ein Monat bekommt seine Fassung beim Abschluss nach Monatsende.', $period)
            : \sprintf('Für %s gibt es keine Fassung %d. Wähle eine Fassung aus der Liste.', $period, $number));
    }

    #[Route('/api/operator/stats/{slug}/{period}/versions', name: 'api_operator_stats_version_create', requirements: ['period' => '\d{4}-\d{2}'], methods: ['POST'])]
    public function create(string $slug, string $period, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->requireOperator();
        $station = $this->access->view($slug);
        $input = JsonInput::of($request);
        $reason = $input->requiredString('reason', 'Grund', 500, 5, true);
        $recount = $input->bool('recount', 'Nach aktuellen Regeln neu zählen');
        $version = $this->closer->newVersion($station, $period, $user->getUserIdentifier(), $reason, $recount);
        $this->audit->record($user, 'stats.version_created', 'station', $station->slug(), [
            'period' => $period, 'version' => $version->version(), 'reason' => $reason, 'recount' => $recount,
        ]);
        $this->em->flush();

        return new JsonResponse($version->summary(), 201);
    }
}
