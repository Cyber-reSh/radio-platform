<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Delivery\Application\DnsQueryFailed;
use App\Delivery\Application\DnsResolver;

/**
 * DNS für Tests. Die Einträge liegen statisch, weil der Testclient den Container zwischen Anfragen behalten oder neu
 * bauen kann; setUp ruft reset() auf.
 */
final class FakeDnsResolver implements DnsResolver
{
    /** @var array<string, list<string>> */
    private static array $cnames = [];
    /** @var array<string, list<string>> */
    private static array $addresses = [];

    /** @var array<string, list<string>> */
    private static array $txt = [];

    private static bool $broken = false;

    /** Der Resolver antwortet nicht, wie bei einer Störung im Netz des Servers. */
    public static function outage(bool $broken = true): void
    {
        self::$broken = $broken;
    }

    public static function remove(string $host): void
    {
        unset(self::$cnames[$host], self::$addresses[$host], self::$txt[$host]);
    }

    private static function answer(string $host): void
    {
        if (self::$broken) {
            throw new DnsQueryFailed($host);
        }
    }

    public static function reset(): void
    {
        self::$broken = false;
        self::$cnames = [];
        self::$addresses = [];
        self::$txt = [];
    }

    public static function txtRecord(string $host, string $value): void
    {
        self::$txt[$host][] = $value;
    }

    public function txt(string $host): array
    {
        self::answer($host);

        return self::$txt[$host] ?? [];
    }

    public static function cname(string $host, string $target): void
    {
        self::$cnames[$host] = [$target];
    }

    /** @param list<string> $addresses */
    public static function address(string $host, array $addresses): void
    {
        self::$addresses[$host] = $addresses;
    }

    public function cnames(string $host): array
    {
        self::answer($host);

        return self::$cnames[$host] ?? [];
    }

    public function addresses(string $host): array
    {
        self::answer($host);
        if (isset(self::$addresses[$host])) {
            return self::$addresses[$host];
        }
        foreach ($this->cnames($host) as $target) {
            return $this->addresses($target);
        }

        return [];
    }
}
