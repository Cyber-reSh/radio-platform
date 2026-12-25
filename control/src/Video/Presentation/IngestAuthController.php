<?php

declare(strict_types=1);

namespace App\Video\Presentation;

use App\Video\Application\IngestAuth;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * MediaMTX fragt hier bei jeder Anmeldung, ob sie gilt (authMethod http). Es wertet nur den Status aus: 200 nimmt an,
 * alles andere lehnt ab. Der Grund steht für den Betreiber in der Antwort und für den Sender in der Oberfläche.
 * Anmeldung über INTERNAL_TOKEN_VIDEO.
 */
#[IsGranted('ROLE_VIDEO', message: 'Dieses Token gehört nicht zur Annahme von Video. Nutze INTERNAL_TOKEN_VIDEO.')]
final readonly class IngestAuthController
{
    /** Größte Anfrage in Byte. MediaMTX schickt ein kleines Objekt; Adressen sind bei RTMP auf 1024 Zeichen begrenzt. */
    private const MAX_BYTES = 16384;

    public function __construct(private IngestAuth $auth)
    {
    }

    #[Route('/api/internal/video/auth', name: 'api_internal_video_auth', methods: ['POST'])]
    public function auth(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        $payload = \strlen($raw) > self::MAX_BYTES ? null : json_decode($raw, true, 8);
        if (!\is_array($payload)) {
            return new JsonResponse(['error' => ['code' => 'invalid_json', 'message' => 'Die Anfrage der Annahme ist kein JSON-Objekt, wie MediaMTX es bei authMethod http schickt. Prüfe authHTTPAddress in dessen Einstellungen.']], 400);
        }
        $decision = $this->auth->decide($payload);
        if ($decision->isAccepted()) {
            // Ohne expireAt gilt die Anmeldung, solange die Verbindung steht.
            return new JsonResponse(new \stdClass());
        }

        return new JsonResponse(['error' => ['code' => $decision->code, 'message' => $decision->message]], $decision->status);
    }
}
