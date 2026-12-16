<?php

declare(strict_types=1);

namespace App\Delivery\Presentation;

use App\Delivery\Application\RoutingTable;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class InternalRoutingController
{
    public function __construct(private RoutingTable $table)
    {
    }

    #[Route('/api/internal/routing', name: 'api_internal_routing', methods: ['GET'])]
    #[IsGranted('ROLE_BALANCER', message: 'Nur der Verteiler darf die Routing-Tabelle lesen. Prüfe CONTROL_TOKEN des balancer gegen INTERNAL_TOKEN_BALANCER.')]
    public function __invoke(): JsonResponse
    {
        return new JsonResponse($this->table->build(), 200, ['Cache-Control' => 'no-store'], false);
    }
}
