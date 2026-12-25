<?php

declare(strict_types=1);

namespace App\Edges\Presentation;

use App\Edges\Application\EdgeCredentials;
use App\Shared\Application\ApiException;
use App\Shared\Presentation\JsonInput;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Schnittstelle für eas: Zugangsdaten eines neuen Edge-Servers ausstellen und beim Abbau löschen. Anmeldung über
 * INTERNAL_TOKEN_EAS.
 */
#[IsGranted('ROLE_EAS', message: 'Nur eas darf Zugangsdaten für Edge-Server ausstellen und löschen. Prüfe INTERNAL_TOKEN_EAS.')]
final readonly class EdgeCredentialsController
{
    public function __construct(private EdgeCredentials $credentials)
    {
    }

    #[Route('/api/internal/edges/{hostname}/credentials', name: 'api_internal_edges_credentials_issue', methods: ['POST'])]
    public function issue(string $hostname, Request $request): JsonResponse
    {
        $group = JsonInput::of($request)->requiredString('group', 'Knotengruppe', 32);

        return new JsonResponse(['values' => $this->credentials->issue($hostname, $group)], 201);
    }

    #[Route('/api/internal/edges/{hostname}/credentials', name: 'api_internal_edges_credentials_revoke', methods: ['DELETE'])]
    public function revoke(string $hostname): Response
    {
        if (!$this->credentials->revoke($hostname)) {
            throw new ApiException(404, 'edge_unknown', \sprintf('Einen Edge-Server „%s“ kennt control nicht; es gibt nichts zu löschen.', $hostname));
        }

        return new Response(null, 204);
    }
}
