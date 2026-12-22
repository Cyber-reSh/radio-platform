<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

use App\Delivery\Application\DnsResolver;

/**
 * DNS über den Resolver des Systems. Ein Fehler bei der Abfrage zählt wie ein fehlender Eintrag.
 */
final class SystemDnsResolver implements DnsResolver
{
    public function cnames(string $host): array
    {
        $targets = [];
        foreach ($this->records($host, \DNS_CNAME) as $record) {
            if (isset($record['target']) && \is_string($record['target'])) {
                $targets[] = mb_strtolower(rtrim($record['target'], '.'));
            }
        }

        return $targets;
    }

    public function addresses(string $host): array
    {
        $addresses = [];
        foreach ($this->records($host, \DNS_A) as $record) {
            if (isset($record['ip']) && \is_string($record['ip'])) {
                $addresses[] = $record['ip'];
            }
        }
        foreach ($this->records($host, \DNS_AAAA) as $record) {
            if (isset($record['ipv6']) && \is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }

    public function txt(string $host): array
    {
        $values = [];
        foreach ($this->records($host, \DNS_TXT) as $record) {
            if (isset($record['txt']) && \is_string($record['txt'])) {
                $values[] = trim($record['txt']);
            }
        }

        return $values;
    }

    /** @return list<array<string, mixed>> */
    private function records(string $host, int $type): array
    {
        $records = @dns_get_record($host, $type);

        return \is_array($records) ? $records : [];
    }
}
