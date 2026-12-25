<?php

declare(strict_types=1);

namespace App\Edges\Presentation;

use App\Delivery\Application\RoutingTable;
use App\Edges\Application\EdgeDeployment;
use App\Shared\Application\ApiException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Was ein Edge-Server selbst abholt. Angemeldet ist er über EdgeAuthenticator; die Pfade liegen unter /api/edge/ und
 * sind von außen erreichbar, weil die Server über das Internet kommen.
 */
final readonly class EdgeAccessController
{
    private const PLAIN = ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'];

    public function __construct(private EdgeDeployment $deployment, private RoutingTable $routing)
    {
    }

    /** Liste der Mounts, die ein Edge-Server weiterreicht; Icecast liest sie als Antwort auf /admin/streamlist.txt. */
    #[Route('/api/edge/streamlist', name: 'api_edge_streamlist', methods: ['GET'])]
    public function streamlist(): Response
    {
        $mounts = array_map(static fn (array $stream): string => (string) $stream['mount'], $this->routing->build()['streams']);

        return new Response(implode("\n", $mounts)."\n", 200, self::PLAIN);
    }

    /** Prüfung für Traefik: Darf dieser Abruf den Weg der Relays am Origin nehmen? Die Anmeldung ist die Antwort. */
    #[Route('/api/edge/relay-auth', name: 'api_edge_relay_auth', methods: ['GET'])]
    public function relayAuth(): Response
    {
        return new Response(null, 204, ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/edge/certificate', name: 'api_edge_certificate', methods: ['GET'])]
    public function certificate(): Response
    {
        $certificate = $this->deployment->certificate();
        if ($certificate['pem'] === null) {
            throw new ApiException(503, (string) $certificate['code'], (string) $certificate['message']);
        }

        return new Response($certificate['pem'], 200, ['Content-Type' => 'application/x-pem-file', 'Cache-Control' => 'no-store']);
    }

    #[Route('/api/edge/bundle', name: 'api_edge_bundle', methods: ['GET'])]
    public function bundle(): Response
    {
        $file = $this->deployment->bundle() ?? throw new ApiException(503, 'bundle_missing', $this->deployment->bundleMissingMessage());

        return new BinaryFileResponse($file, 200, ['Content-Type' => 'application/gzip', 'Cache-Control' => 'no-store'], false);
    }

    /** Umgebung des Edge-Servers als Zeilen NAME=wert. */
    #[Route('/api/edge/config', name: 'api_edge_config', methods: ['GET'])]
    public function config(): Response
    {
        return new Response(implode("\n", $this->deployment->configLines())."\n", 200, self::PLAIN);
    }
}
