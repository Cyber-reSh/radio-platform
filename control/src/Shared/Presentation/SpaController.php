<?php

declare(strict_types=1);

namespace App\Shared\Presentation;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Liefert die Oberfläche (Vue) für alle Adressen außerhalb von API, Status und Dateien.
 */
final readonly class SpaController
{
    public function __construct(private string $projectDir)
    {
    }

    #[Route('/{path}', name: 'spa', requirements: ['path' => '(?!api/|status/|healthz|app/).*'], defaults: ['path' => ''], methods: ['GET'], priority: -100)]
    public function __invoke(): Response
    {
        $index = $this->projectDir.'/public/app/index.html';
        if (!is_file($index)) {
            return new Response(
                'Die Oberfläche ist noch nicht gebaut. Führe im Ordner control/frontend „npm ci“ und „npm run build“ aus.',
                503,
                ['Content-Type' => 'text/plain; charset=utf-8'],
            );
        }

        return new Response((string) file_get_contents($index), 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-cache',
        ]);
    }
}
