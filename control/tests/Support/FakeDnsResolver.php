<?php

declare(strict_types=1);

namespace App\Tests\Support;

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

    public static function reset(): void
    {
        self::$cnames = [];
        self::$addresses = [];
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
        return self::$cnames[$host] ?? [];
    }

    public function addresses(string $host): array
    {
        if (isset(self::$addresses[$host])) {
            return self::$addresses[$host];
        }
        foreach ($this->cnames($host) as $target) {
            return $this->addresses($target);
        }

        return [];
    }
}
