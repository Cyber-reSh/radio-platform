<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure;

use App\Accounts\Application\SecondFactorDuty;
use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Verlangen die Einstellungen von Betreibern einen zweiten Faktor, bleibt ohne ihn nur das eigene Konto erreichbar, um ihn
 * einzurichten.
 */
final readonly class SecondFactorGateSubscriber implements EventSubscriberInterface
{
    /** Eigenes Konto, Anmeldung und Abmeldung; dazu die Schnittstellen der Dienste, die keine Konten kennen. */
    private const OPEN_PATHS = '~^/api/(me|meta|login|logout|setup|account|passkeys|password|invitations?|shared|internal|ingest)(/|$)~';

    public function __construct(
        private Security $security,
        private SecondFactorDuty $duty,
        private SettingsRegistry $settings,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Nach der Firewall (8), damit die Sitzung bekannt ist.
        return [KernelEvents::REQUEST => ['onRequest', 5]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $path = $event->getRequest()->getPathInfo();
        if (!$event->isMainRequest() || !str_starts_with($path, '/api/') || preg_match(self::OPEN_PATHS, $path) === 1
            || $this->settings->get('auth.operators_need_second_factor') !== true) {
            return;
        }
        $user = $this->security->getUser();
        if ($user instanceof User && $this->duty->isOpen($user)) {
            throw new ApiException(403, 'second_factor_setup_required', 'Betreiber brauchen einen zweiten Faktor. Richte ihn unter „Mein Konto“ ein, danach geht es hier weiter.');
        }
    }
}
