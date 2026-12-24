<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Gegenstellen der Alarmkanäle in Tests. Anfragen und Antworten liegen statisch, weil der Testclient den Container neu
 * bauen kann; setUp ruft forget() auf. Ohne vorgesehene Antwort kommt 200.
 */
final class FakeAlertHttpClient extends MockHttpClient
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    public static array $requests = [];
    /** @var list<MockResponse> */
    private static array $responses = [];

    public function __construct()
    {
        parent::__construct(static function (string $method, string $url, array $options): MockResponse {
            self::$requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift(self::$responses) ?? new MockResponse('{}');
        });
    }

    public static function forget(): void
    {
        self::$requests = [];
        self::$responses = [];
    }

    public static function answer(MockResponse ...$responses): void
    {
        self::$responses = [...self::$responses, ...array_values($responses)];
    }

    /** @return array<string, mixed> Inhalt der Anfrage Nummer $index */
    public static function body(int $index = 0): array
    {
        $body = self::$requests[$index]['options']['body'] ?? '';

        return (array) json_decode(\is_string($body) ? $body : '', true, 512, \JSON_THROW_ON_ERROR);
    }

    public static function header(string $name, int $index = 0): ?string
    {
        foreach ((array) (self::$requests[$index]['options']['headers'] ?? []) as $line) {
            if (\is_string($line) && stripos($line, $name.':') === 0) {
                return trim(substr($line, \strlen($name) + 1));
            }
        }

        return null;
    }
}
