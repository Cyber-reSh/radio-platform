<?php

declare(strict_types=1);

namespace App\Edges\Application;

/**
 * Schreibt Werte in den Schlüsselspeicher von Consul. eas liest dort die Knotengruppen.
 */
interface ConsulKv
{
    /** Ob eine Adresse für Consul eingetragen ist (CONSUL_HTTP_ADDR). Ohne sie sind Edge-Server nicht eingerichtet. */
    public function isConfigured(): bool;

    /** @throws ConsulException mit einer Meldung für den Betreiber */
    public function put(string $key, string $value): void;
}
