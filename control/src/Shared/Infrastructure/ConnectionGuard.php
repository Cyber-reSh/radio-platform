<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Hält die Verbindung zur Datenbank über viele Anfragen hinweg gesund. Im Worker-Betrieb bleibt sie zwischen den
 * Anfragen offen; vor jeder Anfrage räumt dieser Dienst auf, bevor Sitzung, Anmeldung oder Routen sie nutzen:
 *
 * - Eine offen gebliebene Transaktion wird zurückgerollt, damit die nächste Anfrage sauber beginnt.
 * - Eine abgerissene Verbindung wird geschlossen; die nächste Abfrage verbindet neu.
 * - Nach einer Ruhezeit prüft eine kurze Abfrage, ob die Datenbank noch antwortet (etwa nach deren Neustart).
 */
final class ConnectionGuard implements EventSubscriberInterface
{
    private const IDLE_SECONDS_MAX = 3600;
    /** Vor allen anderen Schritten einer Anfrage. */
    private const PRIORITY = 2048;

    private readonly int $idleCheckSeconds;
    private ?int $lastSeenAt = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        string $idleCheckSeconds,
    ) {
        if (!ctype_digit($idleCheckSeconds) || (int) $idleCheckSeconds > self::IDLE_SECONDS_MAX) {
            throw new \InvalidArgumentException(sprintf('DATABASE_IDLE_CHECK_SECONDS muss eine ganze Zahl von 0 bis %d sein, ist aber „%s“. 0 schaltet die Prüfung nach einer Ruhezeit ab.', self::IDLE_SECONDS_MAX, $idleCheckSeconds));
        }
        $this->idleCheckSeconds = (int) $idleCheckSeconds;
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', self::PRIORITY]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->check();
        }
    }

    public function check(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $idle = $this->lastSeenAt === null ? 0 : $now - $this->lastSeenAt;
        $this->lastSeenAt = $now;
        if (!$this->connection->isConnected()) {
            return;
        }

        try {
            if ($this->connection->isTransactionActive()) {
                $this->logger->warning('Eine Transaktion blieb nach der letzten Anfrage offen und wurde zurückgerollt.');
                while ($this->connection->isTransactionActive()) {
                    $this->connection->rollBack();
                }
            }
            if (!$this->reportsHealthy()) {
                $this->drop('Die Verbindung zur Datenbank war abgerissen. Die nächste Abfrage verbindet neu.');

                return;
            }
            if ($this->idleCheckSeconds > 0 && $idle >= $this->idleCheckSeconds) {
                $this->connection->executeQuery('SELECT 1')->free();
            }
        } catch (\Throwable $e) {
            $this->drop('Die Datenbank antwortete auf die Prüfung der Verbindung nicht. Die nächste Abfrage verbindet neu.', $e);
        }
    }

    /** Zustand, den der Treiber ohne Abfrage kennt: Nach einem Abriss meldet er die Verbindung als unbrauchbar. */
    private function reportsHealthy(): bool
    {
        $native = $this->connection->getNativeConnection();
        if (!$native instanceof \PDO) {
            return true;
        }
        $status = $native->getAttribute(\PDO::ATTR_CONNECTION_STATUS);

        return !is_string($status) || str_starts_with($status, 'Connection OK');
    }

    private function drop(string $message, ?\Throwable $cause = null): void
    {
        $this->logger->notice($message, $cause === null ? [] : ['exception' => $cause]);
        $this->connection->close();
    }
}
