<?php

declare(strict_types=1);

namespace App\Tests\Recordings;

use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Chunk\DataChunk;
use Symfony\Component\HttpClient\Chunk\ErrorChunk;
use Symfony\Component\HttpClient\Chunk\LastChunk;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Icecast für die Tests: Jede Verbindung liefert je Sekunde der Testuhr das nächste Stück. MockHttpClient liest eine Antwort
 * im Voraus komplett ein und eignet sich deshalb nicht für einen Stream, der nie endet.
 */
final class FakeStreams implements HttpClientInterface
{
    /** @var list<string> */
    public array $requested = [];

    /** @param \Closure(string $url, int $second): (string|\Throwable|null) $content Text ist Ton, '' bedeutet: nichts gekommen, null: Verbindung beendet */
    public function __construct(private readonly MockClock $clock, private readonly \Closure $content, private readonly int $status = 200)
    {
    }

    /** @return \Closure(string, int): string Ton in Echtzeit, MP3 mit fortlaufend nummerierten Rahmen */
    public static function audio(): \Closure
    {
        return static function (string $url, int $second): string {
            $done = intdiv(($second - 1) * 1000, AudioFixture::MP3_FRAME_MS);

            return AudioFixture::mp3(intdiv($second * 1000, AudioFixture::MP3_FRAME_MS) - $done, $done);
        };
    }

    /** @param array<string, mixed> $options */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->requested[] = $url;

        return new class($this->status, $options['user_data'] ?? null, $url) implements ResponseInterface {
            public int $second = 0;
            public bool $open = true;

            public function __construct(private readonly int $status, private readonly mixed $userData, public readonly string $url)
            {
            }

            public function getStatusCode(): int
            {
                return $this->status;
            }

            public function getHeaders(bool $throw = true): array
            {
                return [];
            }

            public function getContent(bool $throw = true): string
            {
                throw new \LogicException('Ein Stream endet nicht.');
            }

            /** @return array<mixed> */
            public function toArray(bool $throw = true): array
            {
                throw new \LogicException('Ein Stream ist kein JSON.');
            }

            public function cancel(): void
            {
                $this->open = false;
            }

            public function getInfo(?string $type = null): mixed
            {
                return $type === 'user_data' ? $this->userData : null;
            }
        };
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        $responses = $responses instanceof ResponseInterface ? [$responses] : [...$responses];

        return new ResponseStream((function () use ($responses): \Generator {
            while ($responses !== []) {
                $this->clock->sleep(1);
                foreach ($responses as $key => $response) {
                    \assert(property_exists($response, 'second') && property_exists($response, 'open') && property_exists($response, 'url'));
                    if (!$response->open) {
                        unset($responses[$key]);
                        continue;
                    }
                    $piece = $response->getStatusCode() === 200 ? ($this->content)($response->url, ++$response->second) : null;
                    if ($piece === '') {
                        // Wie beim echten Client ist die Antwort nach einer Zeitüberschreitung in diesem Durchlauf raus.
                        unset($responses[$key]);
                        yield $response => new ErrorChunk(0, 'Idle timeout reached');
                    } elseif (\is_string($piece)) {
                        yield $response => new DataChunk(0, $piece);
                    } else {
                        unset($responses[$key]);
                        $response->open = false;
                        yield $response => $piece === null ? new LastChunk() : new ErrorChunk(0, $piece);
                    }
                }
            }
        })());
    }

    /** @param array<string, mixed> $options */
    public function withOptions(array $options): static
    {
        return $this;
    }
}
