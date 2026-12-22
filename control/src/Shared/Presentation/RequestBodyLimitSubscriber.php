<?php

declare(strict_types=1);

namespace App\Shared\Presentation;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Gewöhnliche Anfragen nehmen nur kleine Inhalte an (Einstellung „security.request_body_max_kb“). So kostet ein großer
 * Inhalt an einem öffentlichen Aufruf wie der Anmeldung keinen Speicher fürs Dekodieren. Uploads von Dateien
 * (multipart/form-data) und die Pfade aus „security.large_body_paths“ haben eigene Grenzen.
 */
final readonly class RequestBodyLimitSubscriber implements EventSubscriberInterface
{
    public function __construct(private SettingsRegistry $settings)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Vor Routing, Anmeldung und allen Prüfungen, die den Inhalt lesen.
        return [KernelEvents::REQUEST => ['onRequest', 250]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->isMethodSafe() || str_starts_with((string) $request->headers->get('Content-Type'), 'multipart/form-data')) {
            return;
        }
        $path = $request->getPathInfo();
        foreach ($this->settings->list('security.large_body_paths') as $prefix) {
            if ($prefix !== '' && str_starts_with($path, $prefix)) {
                return;
            }
        }

        $maxKb = $this->settings->int('security.request_body_max_kb');
        if ($this->bodyBytes($request, $maxKb * 1024) > $maxKb * 1024) {
            throw new ApiException(413, 'request_too_large', \sprintf(
                'Die Anfrage ist zu groß: erlaubt sind höchstens %s KB. Kürze den Inhalt und schick sie noch einmal.',
                number_format($maxKb, 0, ',', '.'),
            ));
        }
    }

    /** Länge des Inhalts: die angekündigte, sonst die gelesene bis knapp über die Grenze. */
    private function bodyBytes(Request $request, int $limit): int
    {
        $declared = $request->headers->get('Content-Length');
        if ($declared !== null && ctype_digit($declared) && (int) $declared > $limit) {
            return (int) $declared;
        }
        $stream = $request->getContent(true);
        $read = stream_get_contents($stream, $limit + 1);
        if (stream_get_meta_data($stream)['seekable']) {
            rewind($stream);
        }

        return \strlen((string) $read);
    }
}
