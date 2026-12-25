<?php

declare(strict_types=1);

namespace App\Player\Presentation;

use App\Accounts\Domain\User;
use App\Player\Application\PlayerHosts;
use App\Player\Application\PublicSchedule;
use App\Reports\Domain\StationBranding;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Twig\Environment;

/**
 * Sendeplan für Hörer auf der Hörer-Adresse eines Senders: als JSON und als Seite für ein iframe. Beides gibt es erst,
 * wenn der Sender es einschaltet. Keine Cookies, von jeder Webseite aus lesbar.
 */
final readonly class ScheduleController
{
    private const THEMES = ['light', 'dark', 'auto'];

    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private PlayerHosts $hosts,
        private PublicSchedule $schedule,
        private SettingsRegistry $settings,
        private AuditRecorder $audit,
        private ClockInterface $clock,
        private Environment $twig,
    ) {
    }

    #[Route('/api/stations/{slug}/programme/publication', name: 'api_programme_publication', methods: ['GET'])]
    public function publication(string $slug): JsonResponse
    {
        return $this->describe($this->access->view($slug));
    }

    #[Route('/api/stations/{slug}/programme/publication', name: 'api_programme_publish', methods: ['PATCH'])]
    public function publish(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $public = JsonInput::of($request)->bool('public', 'Sendeplan öffentlich zeigen', $station->isSchedulePublic());
        if ($public !== $station->isSchedulePublic()) {
            $station->publishSchedule($public);
            $station->touch($this->clock->now());
            $this->audit->record($user, 'station.schedule_publication_changed', 'station', $station->slug(), ['public' => $public]);
            $this->em->flush();
        }

        return $this->describe($station);
    }

    // Vorrang vor /player/{id}.json.
    #[Route('/player/schedule.json', name: 'player_schedule_json', methods: ['GET'], priority: 10)]
    public function json(Request $request): JsonResponse
    {
        $station = $this->station($request);
        if (!$station->isSchedulePublic()) {
            throw new ApiException(404, 'schedule_not_public', self::notPublic($station));
        }
        $response = new JsonResponse($this->schedule->toArray($station), 200, ['Cache-Control' => $this->cacheControl()]);
        $response->setEncodingOptions(\JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Cross-Origin-Resource-Policy', 'cross-origin');

        return $response;
    }

    #[Route('/player/schedule', name: 'player_schedule', methods: ['GET'], priority: 10)]
    public function page(Request $request): Response
    {
        $station = $this->station($request);
        $theme = $request->query->getString('theme');
        $script = $this->twig->render('player/schedule.js');
        $public = $station->isSchedulePublic();
        $html = $this->twig->render('player/schedule.html.twig', [
            'station' => $station->name(),
            'theme' => \in_array($theme, self::THEMES, true) ? $theme : 'auto',
            'accent' => $this->em->getRepository(StationBranding::class)->findOneBy(['station' => $station])?->brandColor(),
            'message' => $public ? null : self::notPublic($station),
            'schedule' => $public ? $this->schedule->page($station) : null,
            'script' => $script,
        ]);

        return new Response($html, $public ? 200 : 404, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => $public ? $this->cacheControl() : 'no-store',
            'Content-Security-Policy' => "default-src 'none'; script-src 'sha256-".base64_encode(hash('sha256', $script, true))."'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors *",
        ]);
    }

    private function describe(Station $station): JsonResponse
    {
        $base = $this->hosts->baseUrl($station, null);

        return new JsonResponse([
            'public' => $station->isSchedulePublic(),
            'url' => $base.'/player/schedule',
            'json_url' => $base.'/player/schedule.json',
            'days' => $this->settings->int('player.schedule_days'),
        ]);
    }

    private function station(Request $request): Station
    {
        return $this->hosts->station($request->getHost())
            ?? throw new ApiException(404, 'station_not_found', 'Unter dieser Adresse gibt es keinen Sender. Prüfe die Adresse im Einbettungscode.');
    }

    private function cacheControl(): string
    {
        return 'public, max-age='.$this->settings->int('player.schedule_cache_seconds');
    }

    private static function notPublic(Station $station): string
    {
        return \sprintf('%s zeigt seinen Sendeplan gerade nicht öffentlich. Der Sender schaltet ihn in der Verwaltung im Reiter „Sendeplan“ frei.', $station->name());
    }
}
