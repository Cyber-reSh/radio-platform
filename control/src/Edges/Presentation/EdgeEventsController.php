<?php

declare(strict_types=1);

namespace App\Edges\Presentation;

use App\Edges\Application\EdgeReports;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Schnittstelle für eas: der Stand aller Edge-Server als ein Bericht. Anmeldung über INTERNAL_TOKEN_EAS.
 */
#[IsGranted('ROLE_EAS', message: 'Nur eas darf den Stand der Edge-Server melden. Prüfe INTERNAL_TOKEN_EAS.')]
final readonly class EdgeEventsController
{
    public function __construct(private EdgeReports $reports, private SettingsRegistry $settings)
    {
    }

    #[Route('/api/internal/edges/events', name: 'api_internal_edges_events', methods: ['POST'])]
    public function report(Request $request): Response
    {
        $raw = $request->getContent();
        $limit = $this->settings->int('edges.report_max_kilobytes');
        if (\strlen($raw) > $limit * 1024) {
            throw new ApiException(413, 'report_too_large', \sprintf('Der Bericht von eas ist größer als %d KB. Erhöhe „Größe eines Berichts von eas“ in den Einstellungen oder prüfe, warum so viele Server gemeldet werden.', $limit));
        }
        try {
            $report = json_decode($raw, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiException::invalid('Der Bericht von eas ist kein gültiges JSON. Prüfe, ob eas und control dieselbe Version haben.');
        }
        if (!\is_array($report)) {
            throw ApiException::invalid('Der Bericht von eas muss ein Objekt mit „sent_at“, „nodes“, „groups“ und „problems“ sein.');
        }
        $this->reports->store($report);

        return new Response(null, 204);
    }
}
