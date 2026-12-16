<?php

declare(strict_types=1);

namespace App\Delivery\Application;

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

    /** Gleiche Schreibweise für IPv6, damit 2001:db8::10 und 2001:0db8:0:0:0:0:0:10 gleich zählen. */
    private static function canonical(string $address): string
    {
        $packed = @inet_pton($address);

        return $packed !== false ? (string) inet_ntop($packed) : mb_strtolower($address);
    }
}
