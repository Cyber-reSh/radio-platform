<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Edges\Application\ConsulException;
use App\Edges\Application\ConsulKv;

/**
 * Consul für Tests. Zustand liegt statisch, weil der Testclient den Container neu bauen kann; setUp ruft reset().
 */
final class FakeConsulKv implements ConsulKv
{
    /** @var list<array{string, string}> Schlüssel und Wert jedes Schreibens */
    public static array $writes = [];
    public static ?string $failure = null;
    public static bool $configured = true;

    public static function reset(): void
    {
        self::$writes = [];
        self::$failure = null;
        self::$configured = true;
    }

    /** @return array<string, mixed> Dokument des letzten Schreibens */
    public static function lastDocument(): array
    {
        $last = self::$writes[array_key_last(self::$writes)] ?? throw new \LogicException('Nach Consul wurde nichts geschrieben.');

        return json_decode($last[1], true, 16, \JSON_THROW_ON_ERROR);
    }

    public function isConfigured(): bool
    {
        return self::$configured;
    }

    public function put(string $key, string $value): void
    {
        if (self::$failure !== null) {
            throw new ConsulException(self::$failure);
        }
        self::$writes[] = [$key, $value];
    }
}
