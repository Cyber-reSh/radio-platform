<?php

declare(strict_types=1);

namespace App\Shared\Presentation;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\PlatformConfig;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Schutz vor gefälschten Anfragen (CSRF): Ändernde Aufrufe unter /api/ aus einem Browser kommen nur von der Oberfläche
 * selbst. Das Sitzungs-Cookie allein reicht nicht, denn „SameSite=Lax“ lässt andere Unterdomains derselben Domain zu
 * (Issue 54). Browser schicken bei solchen Aufrufen Origin oder Sec-Fetch-Site mit; Programme ohne beides, etwa Skripte
 * mit eigenem Token, sind nicht betroffen. Interne Dienste und Knoten melden sich mit Token an und bleiben außen vor.
 */
final readonly class OriginCheckSubscriber implements EventSubscriberInterface
{
    private const MESSAGE = 'Diese Änderung kommt von einer anderen Seite und wurde abgelehnt. Öffne die Oberfläche unter ihrer eigenen Adresse und wiederhole die Aktion.';

    public function __construct(private PlatformConfig $platform, private SettingsRegistry $settings)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Vor der Anmeldung (8), damit auch die Anmeldung selbst geschützt ist.
        return [KernelEvents::REQUEST => ['onRequest', 20]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $path = $request->getPathInfo();
        if (!$event->isMainRequest() || $request->isMethodSafe() || !str_starts_with($path, '/api/')
            || str_starts_with($path, '/api/internal/') || str_starts_with($path, '/api/ingest/')) {
            return;
        }

        $origin = $request->headers->get('Origin');
        if ($origin !== null) {
            if (!$this->isOwn($origin, $request)) {
                throw new ApiException(403, 'foreign_origin', self::MESSAGE);
            }

            return;
        }
        if (!\in_array($request->headers->get('Sec-Fetch-Site', 'none'), ['same-origin', 'none'], true)) {
            throw new ApiException(403, 'foreign_origin', self::MESSAGE);
        }
    }

    private function isOwn(string $origin, Request $request): bool
    {
        if (\in_array($origin, $this->settings->list('security.allowed_origins'), true)) {
            return true;
        }
        $parts = parse_url($origin);
        if (!\is_array($parts) || !isset($parts['host'])) {
            return false;
        }
        // Ohne Schema verglichen: Hinter einem Proxy sieht control je nach Einstellung http, der Browser https.
        $given = mb_strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
        $own = array_map(
            static fn (string $host): string => preg_replace('~:(80|443)$~', '', mb_strtolower($host)) ?? $host,
            [$request->getHttpHost(), $this->platform->appHost],
        );

        return \in_array(preg_replace('~:(80|443)$~', '', $given), $own, true);
    }
}
