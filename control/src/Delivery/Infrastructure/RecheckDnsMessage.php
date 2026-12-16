<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

/**
 * Takt des Schedulers für die DNS-Prüfung eigener Domains. Der Handler prüft je Domain, ob
 * `delivery.dns_recheck_interval_seconds` seit der letzten Prüfung vergangen ist.
 */
final readonly class RecheckDnsMessage
{
}
