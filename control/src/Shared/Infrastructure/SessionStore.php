<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Baut den Speicher der Sitzungen in PostgreSQL (Tabelle sessions). Die Verbindung dafür ist von der Verbindung der
 * Anwendung getrennt, weil die Sitzung ihre Zeile für die Dauer der Anfrage in einer eigenen Transaktion sperrt.
 */
final class SessionStore
{
    public static function handler(#[\SensitiveParameter] string $databaseUrl, string $persistent, ?LoggerInterface $logger = null): PdoSessionHandler
    {
        if ($persistent !== '0' && $persistent !== '1') {
            throw new \InvalidArgumentException(sprintf('SESSION_DB_PERSISTENT muss 1 (Verbindung der Sitzungen bleibt bestehen) oder 0 (neue Verbindung je Anfrage) sein, ist aber „%s“.', $persistent));
        }

        return $persistent === '1' ? new PersistentSessionHandler($databaseUrl, $logger) : new PdoSessionHandler($databaseUrl);
    }
}
