<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure;

use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Leert den EntityManager vor jeder Anfrage. Ein Worker beantwortet viele Anfragen nacheinander; ohne diesen Schritt
 * sähe eine Anfrage Datensätze im Stand der vorigen, und nach einem Datenbankfehler bliebe der EntityManager zu.
 *
 * Symfony räumt zwischen zwei Anfragen selbst auf, aber nur Dienste, die schon jemand benutzt hat. Unsere Klassen holen
 * sich den EntityManager direkt, den Dienst „doctrine“ mit seinem Aufräumen braucht erst die Anmeldung.
 */
final readonly class EntityManagerReset implements EventSubscriberInterface
{
    /** Nach dem ConnectionGuard (2048), der offene Transaktionen beendet, und vor Sitzung, Anmeldung und Routen. */
    private const PRIORITY = 2040;

    public function __construct(private ManagerRegistry $doctrine)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', self::PRIORITY]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && $this->doctrine instanceof ResetInterface) {
            $this->doctrine->reset();
        }
    }
}
