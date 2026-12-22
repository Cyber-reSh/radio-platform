<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Sitzungen in PostgreSQL über eine dauerhafte Verbindung: Sie bleibt je PHP-Thread bestehen und wird bei jeder
 * Anfrage wiederverwendet (gemessen 2,5 ms gegenüber 19 ms für eine neue Verbindung mit Anmeldung).
 *
 * PHP erkennt eine abgerissene dauerhafte Verbindung erst an einer fehlgeschlagenen Abfrage (gemessen mit PHP 8.4 und
 * 8.5: der erste Zugriff nach dem Abriss scheitert, der zweite verbindet neu). Das Lesen der Sitzung ist der erste
 * Zugriff jeder Anfrage; scheitert er, verbindet dieser Speicher einmal neu und liest noch einmal. Nach einem Neustart
 * der Datenbank läuft die nächste Anfrage so ohne Fehler.
 */
final class PersistentSessionHandler extends PdoSessionHandler
{
    private string $savePath = '';
    private string $sessionName = '';

    public function __construct(#[\SensitiveParameter] string $databaseUrl, private readonly ?LoggerInterface $logger = null)
    {
        parent::__construct($databaseUrl, ['db_connection_options' => [\PDO::ATTR_PERSISTENT => true]]);
    }

    public function open(string $savePath, string $sessionName): bool
    {
        $this->savePath = $savePath;
        $this->sessionName = $sessionName;

        return parent::open($savePath, $sessionName);
    }

    public function read(#[\SensitiveParameter] string $sessionId): string|false
    {
        try {
            return parent::read($sessionId);
        } catch (\PDOException $e) {
            $this->logger?->notice('Die Verbindung der Sitzungen zur Datenbank war abgerissen. Sie wird neu aufgebaut.', ['exception' => $e]);
            parent::close();
            parent::open($this->savePath, $this->sessionName);

            return parent::read($sessionId);
        }
    }
}
