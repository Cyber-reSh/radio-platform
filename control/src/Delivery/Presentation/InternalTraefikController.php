<?php

declare(strict_types=1);

namespace App\Delivery\Presentation;

use App\Delivery\Application\TraefikConfig;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class InternalTraefikController
{
    public function __construct(private TraefikConfig $config)
    {
    }

    #[Route('/api/internal/traefik', name: 'api_internal_traefik', methods: ['GET'])]
    #[IsGranted('ROLE_TRAEFIK', message: 'Nur Traefik darf die Router der eigenen Domains lesen. Prüfe das Token im HTTP-Provider gegen INTERNAL_TOKEN_TRAEFIK.')]
    public function __invoke(): JsonResponse
    {
        $config = $this->config->build();

        return new JsonResponse($config === [] ? new \stdClass() : $config, 200, ['Cache-Control' => 'no-store']);
    }
}
