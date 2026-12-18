<?php

declare(strict_types=1);

namespace App\Delivery\Application;

use App\Delivery\Domain\CustomHost;
use App\Shared\Application\PlatformConfig;

/**
 * Prüft, ob eine eigene Domain eines Senders bei der Plattform ankommt: per CNAME auf PLATFORM_HOST oder mit
 * Adressen, die alle in PLATFORM_PUBLIC_IPS stehen. Ist PLATFORM_PUBLIC_IPS leer, gelten die Adressen von PLATFORM_HOST.
 */
final readonly class DnsCheck
{
    public function __construct(private DnsResolver $resolver, private PlatformConfig $platform)
    {
    }

    public function pointsToPlatform(string $host): bool
    {
        return $this->check($host)->ok;
    }

    public function check(string $host): DnsCheckResult
    {
        $host = mb_strtolower(rtrim($host, '.'));
        $target = $this->platform->platformHost;
        $cnames = $this->resolver->cnames($host);
        $addresses = $this->resolver->addresses($host);

        if (\in_array($target, $cnames, true)) {
            return new DnsCheckResult(true, \sprintf('%s zeigt per CNAME auf %s.', $host, $target), $cnames, $addresses);
        }
        if ($addresses === []) {
            return new DnsCheckResult(false, \sprintf('Für %s gibt es noch keinen DNS-Eintrag. Lege beim Anbieter der Domain einen CNAME auf %s an.', $host, $target), $cnames, $addresses);
        }

        $expected = $this->platform->platformPublicIps !== [] ? $this->platform->platformPublicIps : $this->resolver->addresses($target);
        if ($expected === []) {
            return new DnsCheckResult(false, \sprintf('Die Adressen der Plattform sind unbekannt, weil %s nicht aufgelöst wird und PLATFORM_PUBLIC_IPS leer ist. Frag den Betrieb der Plattform.', $target), $cnames, $addresses);
        }

        $expected = array_map(self::canonical(...), $expected);
        $foreign = array_values(array_filter($addresses, static fn (string $a): bool => !\in_array(self::canonical($a), $expected, true)));
        if ($foreign === []) {
            return new DnsCheckResult(true, \sprintf('%s zeigt auf die Plattform (%s).', $host, implode(', ', $addresses)), $cnames, $addresses);
        }

        return new DnsCheckResult(false, \sprintf(
            '%s zeigt auf %s. Das ist nicht die Plattform (%s). Ändere den Eintrag beim Anbieter der Domain auf einen CNAME nach %s.',
            $host,
            implode(', ', $foreign),
            implode(', ', $expected),
            $target,
        ), $cnames, $addresses);
    }

    /** Beide Prüfungen einer eigenen Domain ausführen und festhalten: zeigt sie auf die Plattform, und ist der Weg zum Zertifikat bereit? */
    public function refresh(CustomHost $host, \DateTimeImmutable $now): void
    {
        $result = $this->check($host->host());
        $host->recordDnsCheck($result->ok, $result->message, $now);
        $tls = $this->checkTls($host->host(), $host->tlsMethod(), $result->ok);
        $host->recordTlsCheck($tls->ok, $tls->message);
    }

    /** Prüft den gewählten Weg zum Zertifikat. */
    public function checkTls(string $host, string $method, bool $pointsToPlatform): DnsCheckResult
    {
        $host = mb_strtolower(rtrim($host, '.'));
        if ($method === CustomHost::TLS_HTTP) {
            return $pointsToPlatform
                ? new DnsCheckResult(true, 'Das Zertifikat kommt über HTTP. Port 80 der Plattform muss dafür von außen erreichbar sein.', [], [])
                : new DnsCheckResult(false, 'Das Zertifikat kommt, sobald die Domain auf die Plattform zeigt.', [], []);
        }
        $target = $this->platform->acmeAliasTargetFor($host);
        if ($target === null) {
            return new DnsCheckResult(false, 'Zertifikate über DNS-Alias sind auf dieser Plattform aus. Wähle HTTP oder frag den Betrieb der Plattform.', [], []);
        }
        $name = '_acme-challenge.'.$host;
        $cnames = $this->resolver->cnames($name);
        if (\in_array($target, $cnames, true)) {
            return new DnsCheckResult(true, \sprintf('%s zeigt per CNAME auf %s. Das Zertifikat kommt über DNS.', $name, $target), $cnames, []);
        }
        if ($cnames === []) {
            return new DnsCheckResult(false, \sprintf('Für das Zertifikat fehlt der Eintrag %s als CNAME auf %s. Lege ihn beim Anbieter der Domain an und prüfe dann erneut.', $name, $target), [], []);
        }

        return new DnsCheckResult(false, \sprintf('%s zeigt auf %s, nötig ist %s. Ändere den CNAME beim Anbieter der Domain und prüfe dann erneut.', $name, implode(', ', $cnames), $target), $cnames, []);
    }

    /** @return list<array{name: string, type: string, value: string}> Einträge, die der Sender beim Anbieter der Domain anlegt */
    public function requiredRecords(CustomHost $host): array
    {
        $records = [['name' => $host->host(), 'type' => 'CNAME', 'value' => $this->platform->platformHost]];
        $target = $this->platform->acmeAliasTargetFor($host->host());
        if ($host->tlsMethod() === CustomHost::TLS_DNS_ALIAS && $target !== null) {
            $records[] = ['name' => '_acme-challenge.'.$host->host(), 'type' => 'CNAME', 'value' => $target];
        }

        return $records;
    }

    /** Gleiche Schreibweise für IPv6, damit 2001:db8::10 und 2001:0db8:0:0:0:0:0:10 gleich zählen. */
    private static function canonical(string $address): string
    {
        $packed = @inet_pton($address);

        return $packed !== false ? (string) inet_ntop($packed) : mb_strtolower($address);
    }
}
