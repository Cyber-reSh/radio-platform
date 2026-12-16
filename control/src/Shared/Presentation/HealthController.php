<?php

declare(strict_types=1);

namespace App\Shared\Presentation;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final readonly class HealthController
{
    public function __construct(private Connection $connection)
    {
    }

    #[Route('/healthz', name: 'health', methods: ['GET', 'HEAD'])]
    public function __invoke(): JsonResponse
    {
        try {
            $this->connection->executeQuery('SELECT 1')->fetchOne();
        } catch (\Throwable) {
            return new JsonResponse(['status' => 'error', 'message' => 'Die Datenbank antwortet nicht. Prüfe den Dienst postgres und die Variable DATABASE_URL.'], 503);
        }

        return new JsonResponse(['status' => 'ok']);
    }
}
