<?php

declare(strict_types=1);

namespace App\Reports\Presentation;

use App\Accounts\Domain\Membership;
use App\Accounts\Domain\User;
use App\Reports\Application\LogoFile;
use App\Reports\Application\MediaReport;
use App\Reports\Application\PdfRenderer;
use App\Reports\Domain\ReportShare;
use App\Reports\Domain\StationBranding;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Application\PlatformConfig;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use App\Stats\Application\PeriodCloser;
use App\Stats\Domain\ReportVersion;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Mediadaten eines Senders: Bericht als JSON und PDF, Logo und Farbe, Freigabelinks. Lesen dürfen Betrieb, Team und
 * Werbekunden des Senders; Logo, Farbe und Links ändert der Sender-Admin. Gezeigt werden nur Fassungen.
 */
final readonly class ReportController
{
    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private PeriodCloser $closer,
        private MediaReport $report,
        private PdfRenderer $pdf,
        private SettingsRegistry $settings,
        private AuditRecorder $audit,
        private PlatformConfig $platform,
        private ClockInterface $clock,
    ) {
    }

    /** Sender, deren Mediadaten das Konto sehen darf; für Werbekunden die Startseite. */
    #[Route('/api/reports/stations', name: 'api_report_stations', methods: ['GET'])]
    public function stations(#[CurrentUser] User $user): JsonResponse
    {
        if ($user->isOperator()) {
            /** @var list<Station> $stations */
            $stations = $this->em->getRepository(Station::class)->findBy([], ['name' => 'ASC']);
        } else {
            $stations = array_map(static fn (Membership $m): Station => $m->station(), $user->memberships());
            usort($stations, static fn (Station $a, Station $b): int => strcmp($a->name(), $b->name()));
        }

        return new JsonResponse(['stations' => array_map(fn (Station $s): array => [
            'slug' => $s->slug(),
            'name' => $s->name(),
            'periods' => array_values(array_map(
                static fn (ReportVersion $v): array => ['period' => $v->period(), 'version' => $v->version()],
                array_filter($this->closer->versions($s), static fn (ReportVersion $v): bool => !$v->isSuperseded()),
            )),
        ], $stations)]);
    }

    #[Route('/api/stations/{slug}/reports/{period}', name: 'api_report_show', requirements: ['period' => '\d{4}-\d{2}'], methods: ['GET'])]
    public function show(string $slug, string $period, Request $request): JsonResponse
    {
        $station = $this->access->reports($slug);
        $version = $this->version($station, $period, $request->query->getInt('version'));

        return new JsonResponse($this->report->build($version, $this->branding($station)) + [
            'pdf_url' => \sprintf('/api/stations/%s/reports/%s/report.pdf?version=%d', $station->slug(), $period, $version->version()),
            'logo_url' => $this->branding($station)?->logo() === null ? null : \sprintf('/api/stations/%s/logo', $station->slug()),
        ]);
    }

    #[Route('/api/stations/{slug}/reports/{period}/report.pdf', name: 'api_report_pdf', requirements: ['period' => '\d{4}-\d{2}'], methods: ['GET'])]
    public function pdf(string $slug, string $period, Request $request): Response
    {
        $station = $this->access->reports($slug);
        $version = $this->version($station, $period, $request->query->getInt('version'));

        return self::pdfResponse($this->pdf->render($this->report->build($version, $this->branding($station)), $this->branding($station)), $station, $version);
    }

    #[Route('/api/stations/{slug}/logo', name: 'api_station_logo', methods: ['GET'])]
    public function logo(string $slug): Response
    {
        return self::logoResponse($this->branding($this->access->reports($slug)));
    }

    #[Route('/api/stations/{slug}/branding', name: 'api_station_branding_show', methods: ['GET'])]
    public function showBranding(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);

        return new JsonResponse($this->brandingArray($station));
    }

    #[Route('/api/stations/{slug}/branding', name: 'api_station_branding_update', methods: ['PUT'])]
    public function updateBranding(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $color = JsonInput::of($request)->string('brand_color', 'Farbe', false, 7);
        $color = $color === null ? null : mb_strtolower($color);
        if ($color !== null && preg_match(StationBranding::COLOR_PATTERN, $color) !== 1) {
            throw ApiException::invalid('Die Farbe steht als #rrggbb, etwa #0a86ad.', ['brand_color' => 'Farbe als #rrggbb.']);
        }
        $this->brandingFor($station)->setBrandColor($color, $this->clock->now());
        $this->audit->record($user, 'station.branding_changed', 'station', $station->slug(), ['brand_color' => $color]);
        $this->em->flush();

        return new JsonResponse($this->brandingArray($station));
    }

    #[Route('/api/stations/{slug}/logo', name: 'api_station_logo_upload', methods: ['POST'])]
    public function uploadLogo(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $file = $request->files->get('logo');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw ApiException::invalid('Es kam keine Datei an. Wähle ein Logo als PNG oder SVG und lade es im Feld „logo“ hoch.', ['logo' => 'Datei fehlt.']);
        }
        $data = (string) file_get_contents($file->getPathname());
        $type = LogoFile::check($data, $this->settings->int('reports.logo_max_bytes'), $this->settings->int('reports.logo_max_pixels'));
        $this->brandingFor($station)->setLogo($data, $type, $this->clock->now());
        $this->audit->record($user, 'station.logo_changed', 'station', $station->slug(), ['type' => $type, 'bytes' => \strlen($data)]);
        $this->em->flush();

        return new JsonResponse($this->brandingArray($station));
    }

    #[Route('/api/stations/{slug}/logo', name: 'api_station_logo_delete', methods: ['DELETE'])]
    public function deleteLogo(string $slug, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $this->brandingFor($station)->setLogo(null, null, $this->clock->now());
        $this->audit->record($user, 'station.logo_removed', 'station', $station->slug());
        $this->em->flush();

        return new JsonResponse($this->brandingArray($station));
    }

    #[Route('/api/stations/{slug}/shares', name: 'api_report_shares', methods: ['GET'])]
    public function shares(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);
        // Links aus Monatsmails nennen die Adresse des Empfängers; die sieht nur der Sender-Admin.
        $filter = ['station' => $station] + ($this->access->mayManage($station) ? [] : ['byMail' => false]);
        /** @var list<ReportShare> $shares */
        $shares = $this->em->getRepository(ReportShare::class)->findBy($filter, ['createdAt' => 'DESC']);
        $now = $this->clock->now();

        return new JsonResponse(['shares' => array_map(static fn (ReportShare $s): array => $s->toArray($now), $shares)]);
    }

    #[Route('/api/stations/{slug}/reports/{period}/shares', name: 'api_report_share_create', requirements: ['period' => '\d{4}-\d{2}'], methods: ['POST'])]
    public function share(string $slug, string $period, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $this->version($station, $period, 0);
        $input = JsonInput::of($request);
        $max = $this->settings->int('reports.share_max_days');
        $days = $input->int('days', 'Gültigkeit in Tagen', false, 1, $max) ?? min($max, $this->settings->int('reports.share_default_days'));
        $token = bin2hex(random_bytes(32));
        $now = $this->clock->now();
        $share = new ReportShare($station, $period, hash('sha256', $token), $now->modify(\sprintf('+%d days', $days)), $user->getUserIdentifier(), $now, $input->string('label', 'Bezeichnung', false, 200));
        $this->em->persist($share);
        $this->audit->record($user, 'report.shared', 'station', $station->slug(), ['period' => $period, 'days' => $days, 'share' => $share->id()->toRfc4122()]);
        $this->em->flush();

        // Der Link steht nur in dieser Antwort; gespeichert ist allein sein Hash.
        return new JsonResponse($share->toArray($now) + ['url' => \sprintf('https://%s/shared#%s', $this->platform->appHost, $token)], 201);
    }

    #[Route('/api/stations/{slug}/shares/{id}', name: 'api_report_share_revoke', methods: ['DELETE'])]
    public function revoke(string $slug, string $id, #[CurrentUser] User $user): Response
    {
        $station = $this->access->manage($slug);
        $share = Uuid::isValid($id) ? $this->em->find(ReportShare::class, Uuid::fromString($id)) : null;
        if (!$share instanceof ReportShare || !$share->station()->id()->equals($station->id())) {
            throw ApiException::notFound('Diesen Freigabelink gibt es bei diesem Sender nicht. Lade die Liste neu.');
        }
        $share->revoke($this->clock->now());
        $this->audit->record($user, 'report.share_revoked', 'station', $station->slug(), ['share' => $id, 'period' => $share->period()]);
        $this->em->flush();

        return new Response(null, 204);
    }

    public static function pdfResponse(string $pdf, Station $station, ReportVersion $version): Response
    {
        return new Response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => \sprintf('inline; filename="mediadaten-%s-%s-fassung-%d.pdf"', $station->slug(), $version->period(), $version->version()),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public static function logoResponse(?StationBranding $branding): Response
    {
        $logo = $branding?->logo();
        if ($branding === null || $logo === null || $branding->logoType() === null) {
            throw ApiException::notFound('Dieser Sender hat noch kein Logo hinterlegt.');
        }

        return new Response($logo, 200, [
            'Content-Type' => $branding->logoType(),
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    private function version(Station $station, string $period, int $number): ReportVersion
    {
        foreach ($this->closer->versions($station) as $version) {
            if ($version->period() === $period && ($number === 0 ? !$version->isSuperseded() : $version->version() === $number)) {
                return $version;
            }
        }

        throw ApiException::notFound(\sprintf('Für %s gibt es noch keine Mediadaten. Ein Monat bekommt sie mit seinem Abschluss nach Monatsende.', $period));
    }

    private function branding(Station $station): ?StationBranding
    {
        return $this->em->getRepository(StationBranding::class)->findOneBy(['station' => $station]);
    }

    private function brandingFor(Station $station): StationBranding
    {
        $branding = $this->branding($station);
        if ($branding === null) {
            $branding = new StationBranding($station, $this->clock->now());
            $this->em->persist($branding);
        }

        return $branding;
    }

    /** @return array<string, mixed> */
    private function brandingArray(Station $station): array
    {
        $branding = $this->branding($station);

        return [
            'brand_color' => $branding?->brandColor(),
            'default_brand_color' => $this->settings->string('reports.default_brand_color'),
            'logo_url' => $branding?->logo() === null ? null : \sprintf('/api/stations/%s/logo', $station->slug()),
            'logo_type' => $branding?->logoType(),
            'logo_max_bytes' => $this->settings->int('reports.logo_max_bytes'),
        ];
    }
}
