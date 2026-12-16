<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure;

use App\Accounts\Application\OperatorExists;
use App\Settings\Application\SettingsRegistry;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Ohne Administrator führt jede Adresse auf die Ersteinrichtung (/setup). Danach antwortet /setup mit 404.
 */
final readonly class SetupGateSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private OperatorExists $operatorExists,
        private SettingsRegistry $settings,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Vor dem Routing (32), damit auch unbekannte Pfade auf die Ersteinrichtung führen.
        return [KernelEvents::REQUEST => ['onRequest', 40]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $path = $event->getRequest()->getPathInfo();
        $isSetupPath = $path === '/setup' || $path === '/api/setup';

        if ($this->operatorExists->check()) {
            if ($isSetupPath) {
                throw new NotFoundHttpException('Die Ersteinrichtung ist abgeschlossen.');
            }

            return;
        }

        if ($isSetupPath) {
            return;
        }
        foreach ($this->settings->list('setup.exempt_paths') as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return;
            }
        }
        $event->setResponse(new RedirectResponse('/setup'));
    }
}
