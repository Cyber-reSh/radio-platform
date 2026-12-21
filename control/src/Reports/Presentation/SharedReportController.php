<?php

declare(strict_types=1);

namespace App\Reports\Presentation;

use App\Reports\Application\MediaReport;
use App\Reports\Application\PdfRenderer;
use App\Reports\Domain\ReportShare;
use App\Reports\Domain\StationBranding;
use App\Shared\Application\ApiException;
use App\Stats\Application\PeriodCloser;
use App\Stats\Domain\ReportVersion;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use App\Shared\Presentation\LinkToken;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Öffentliche Mediadaten über einen Freigabelink: immer die aktuelle Fassung des freigegebenen Monats, nie Live-Daten.
 */
final readonly class SharedReportController
{
    public function __construct(
        private EntityManagerInterface $em,
        private PeriodCloser $closer,
        private MediaReport $report,
        private PdfRenderer $pdf,
        private ClockInterface $clock,
    ) {
    }

    /** Mediadaten zum Token aus der Kopfzeile X-Link-Token; PDF und Logo lädt die Oberfläche ebenfalls mit Kopfzeile. */
    #[Route('/api/shared', name: 'api_shared_report_by_header', methods: ['GET'])]
    public function showByHeader(Request $request): JsonResponse
    {
        return $this->show(LinkToken::from($request), false);
    }

    #[Route('/api/shared/report.pdf', name: 'api_shared_report_pdf_by_header', methods: ['GET'])]
    public function pdfByHeader(Request $request): Response
    {
        return $this->pdf(LinkToken::from($request));
    }

    #[Route('/api/shared/logo', name: 'api_shared_logo_by_header', methods: ['GET'])]
    public function logoByHeader(Request $request): Response
    {
        return $this->logo(LinkToken::from($request));
    }

    /** Für Links aus der Zeit davor, die das Token im Pfad tragen. */
    #[Route('/api/shared/{token}', name: 'api_shared_report', requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET'])]
    public function show(string $token, bool $tokenInPath = true): JsonResponse
    {
        [$share, $version, $branding] = $this->resolve($token);
        $base = $tokenInPath ? '/api/shared/'.$token : '/api/shared';

        return new JsonResponse($this->report->build($version, $branding) + [
            'expires_at' => $share->toArray($this->clock->now())['expires_at'],
            'pdf_url' => $base.'/report.pdf',
            'logo_url' => $branding?->logo() === null ? null : $base.'/logo',
        ], 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
    }

    #[Route('/api/shared/{token}/report.pdf', name: 'api_shared_report_pdf', requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET'])]
    public function pdf(string $token): Response
    {
        [, $version, $branding] = $this->resolve($token);
        $response = ReportController::pdfResponse($this->pdf->render($this->report->build($version, $branding), $branding), $version->station(), $version);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    #[Route('/api/shared/{token}/logo', name: 'api_shared_logo', requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET'])]
    public function logo(string $token): Response
    {
        return ReportController::logoResponse($this->resolve($token)[2]);
    }

    /** @return array{ReportShare, ReportVersion, ?StationBranding} */
    private function resolve(string $token): array
    {
        $share = $this->em->getRepository(ReportShare::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        if (!$share instanceof ReportShare) {
            throw ApiException::notFound('Diesen Link gibt es nicht. Prüf, ob er vollständig kopiert ist, oder frag beim Sender nach einem neuen Link.');
        }
        if ($share->isRevoked()) {
            throw ApiException::notFound('Diese Freigabe wurde zurückgezogen. Frag beim Sender nach einem neuen Link.');
        }
        if ($share->isExpired($this->clock->now())) {
            throw ApiException::notFound('Diese Freigabe ist abgelaufen. Frag beim Sender nach einem neuen Link.');
        }
        $version = $this->closer->current($share->station(), $share->period());
        if ($version === null) {
            throw ApiException::notFound('Zu dieser Freigabe gibt es keine Mediadaten mehr. Frag beim Sender nach einem neuen Link.');
        }

        return [$share, $version, $this->em->getRepository(StationBranding::class)->findOneBy(['station' => $share->station()])];
    }
}
