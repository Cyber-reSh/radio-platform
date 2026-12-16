<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Sound\Application\SoundAgent;
use App\Sound\Application\SoundAgentException;
use App\Stations\Domain\Station;

/**
 * encoder-agent für Tests. Zustand liegt statisch, weil der Testclient den Container neu bauen kann; setUp ruft reset().
 */
final class FakeSoundAgent implements SoundAgent
{
    /** @var list<array{string, string, mixed}> */
    public static array $calls = [];
    public static ?SoundAgentException $failure = null;
    /** @var array<string, mixed> */
    public static array $meters = ['input' => ['momentary' => -14.0]];
    /** @var array<string, mixed> */
    public static array $preview = ['active' => true, 'clients' => 0, 'processed' => true];

    public static function reset(): void
    {
        self::$calls = [];
        self::$failure = null;
        self::$meters = ['input' => ['momentary' => -14.0]];
        self::$preview = ['active' => true, 'clients' => 0, 'processed' => true];
    }

    /** @return array{string, string, mixed} Aufruf Nummer $index */
    public static function call(int $index): array
    {
        return self::$calls[$index] ?? throw new \LogicException(sprintf('Aufruf %d gab es nicht.', $index));
    }

    public function apply(Station $station, array $payload): void
    {
        $this->record('apply', $station, $payload);
    }

    public function meters(Station $station): array
    {
        $this->record('meters', $station, null);

        return self::$meters;
    }

    public function preview(Station $station, string $action): array
    {
        $this->record('preview', $station, $action);

        return self::$preview;
    }

    public function previewStream(Station $station, int $maxSeconds): iterable
    {
        $this->record('stream', $station, $maxSeconds);
        yield 'ID3';
        yield 'mp3-daten';
    }

    private function record(string $call, Station $station, mixed $data): void
    {
        self::$calls[] = [$call, $station->slug(), $data];
        if (self::$failure !== null) {
            throw self::$failure;
        }
    }
}
