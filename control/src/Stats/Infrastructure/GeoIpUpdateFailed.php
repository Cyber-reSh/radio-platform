<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

/** Die GeoIP-Datenbank ließ sich nicht aktualisieren; die Meldung nennt Ursache und nächsten Schritt. */
final class GeoIpUpdateFailed extends \RuntimeException
{
}
