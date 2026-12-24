<?php

declare(strict_types=1);

namespace App\Shared\Presentation;

use App\Settings\Application\SettingValidationError;
use App\Shared\Application\ApiException;
use App\Shared\Application\UniqueConflicts;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

/**
 * Formt jeden Fehler unter /api/ in {"error": {"code", "message"}} mit deutscher Meldung, unter /status/ in Text.
 */
final readonly class ApiErrorSubscriber implements EventSubscriberInterface
{
    public function __construct(private LoggerInterface $logger, private Security $security)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Vor dem Fehlerhandler der Security (Priorität 1), damit AccessDenied hier als 403 endet.
        return [KernelEvents::EXCEPTION => ['onException', 2]];
    }

    public function onException(ExceptionEvent $event): void
    {
        $path = $event->getRequest()->getPathInfo();
        $isApi = str_starts_with($path, '/api/');
        $isStatus = str_starts_with($path, '/status/');
        // Öffentliche Pfade des Players: Fehler als JSON, lesbar auch für fremde Seiten (CORS).
        $isPlayer = str_starts_with($path, '/player/') || str_starts_with($path, '/now-playing');
        if (!$isApi && !$isStatus && !$isPlayer) {
            return;
        }

        $e = $event->getThrowable();
        if ($e instanceof UniqueConstraintViolationException) {
            $e = UniqueConflicts::translate($e) ?? $e;
        }
        $details = [];
        if ($e instanceof ApiException) {
            [$status, $code, $message, $details] = [$e->status, $e->errorCode, $e->getMessage(), $e->details];
        } elseif ($e instanceof SettingValidationError) {
            [$status, $code, $message] = [422, 'invalid_setting', $e->getMessage()];
            $details = ['fields' => ['value' => $e->getMessage()]];
        } elseif ($e instanceof AccessDeniedException) {
            if ($this->security->getUser() === null) {
                // Nicht angemeldet: Die Security antwortet mit 401 über den Einstiegspunkt.
                return;
            }
            // Interne Dienste bekommen den Grund aus #[IsGranted(message: …)], etwa welches Token fehlt.
            $internal = str_starts_with($event->getRequest()->getPathInfo(), '/api/internal/') && $e->getMessage() !== 'Access Denied.';
            [$status, $code, $message] = [403, 'forbidden', $internal ? $e->getMessage() : 'Dafür fehlen dir die Rechte. Frag einen Administrator deines Senders.'];
        } elseif ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            [$code, $message] = match ($status) {
                404 => ['not_found', 'Diese Adresse gibt es nicht. Prüfe den Pfad.'],
                405 => ['method_not_allowed', 'Diese Adresse unterstützt die Methode nicht. Prüfe, ob GET, POST, PATCH oder DELETE gemeint ist.'],
                403 => ['forbidden', 'Dafür fehlen dir die Rechte. Frag einen Administrator deines Senders.'],
                429 => ['too_many_requests', 'Zu viele Anfragen in kurzer Zeit. Warte einen Moment und versuch es noch einmal.'],
                default => ['http_error', sprintf('Die Anfrage konnte nicht bearbeitet werden (Status %d). Versuch es noch einmal.', $status)],
            };
        } else {
            $id = Uuid::v4()->toRfc4122();
            $this->logger->error('Unerwarteter Fehler {id}: {message}', ['id' => $id, 'message' => $e->getMessage(), 'exception' => $e]);
            $status = 500;
            $code = 'internal_error';
            $message = sprintf('Etwas ist auf dem Server schiefgelaufen. Versuch es noch einmal; bleibt der Fehler, melde dich mit der Fehlerkennung %s.', $id);
            $details = ['error_id' => $id];
        }

        if ($isStatus) {
            $event->setResponse(new Response($message, $status, ['Content-Type' => 'text/plain; charset=utf-8']));

            return;
        }

        $response = new JsonResponse(['error' => ['code' => $code, 'message' => $message] + $details], $status);
        if ($isPlayer) {
            $response->headers->set('Access-Control-Allow-Origin', '*');
            $response->headers->set('Cache-Control', 'no-store');
        }
        $event->setResponse($response);
    }
}
