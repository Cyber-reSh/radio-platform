<?php

declare(strict_types=1);

namespace App\Delivery\Application;

/** Die Abfrage kam nicht durch. Ob es den Eintrag gibt, ist damit offen; ein fehlender Eintrag ist eine leere Liste. */
final class DnsQueryFailed extends \RuntimeException
{
    public function __construct(public readonly string $host)
    {
        parent::__construct(\sprintf('Die DNS-Abfrage für %s kam nicht durch. Prüfe die Namensauflösung des Servers.', $host));
    }
}
