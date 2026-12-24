<?php

declare(strict_types=1);

namespace App\Tests\Player;

use App\Encoder\Application\EventHandler;
use App\Player\Application\CoverLookup;
use App\Player\Application\NowPlaying;
use App\Player\Domain\CoverArt;
use App\Player\Infrastructure\FindCoverHandler;
use App\Player\Infrastructure\FindCoverMessage;
use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** Cover werden beim Titelwechsel gesucht, gleich ob gerade ein Player offen ist. */
final class CoverRequestsTest extends ApiTestCase
{
    private int $searches = 0;

    public function testEveryNewTitleIsSearchedWithoutAPlayer(): void
    {
        $station = $this->createStation('visador');
        $this->titleChanged('Unheilig', 'Wunderschön', '12:00:00');
        $this->titleChanged('Unheilig', 'Wunderschön', '12:00:20');
        $this->titleChanged('Santiano', 'Frei wie der Wind', '12:04:00');

        self::assertSame([['Unheilig', 'Wunderschön', 1], ['Santiano', 'Frei wie der Wind', 1]], $this->requested());

        $clock = new MockClock('2026-12-19 12:04:01');
        $handler = $this->handler([self::cover('a'), self::cover('b')], $clock);
        $handler(new FindCoverMessage('Unheilig', 'Wunderschön'));
        $handler(new FindCoverMessage('Santiano', 'Frei wie der Wind'));
        $data = $this->service(NowPlaying::class)->for($this->fresh($station), 5, false);
        self::assertSame('https://is1.example/b/600x600bb.jpg', $data['track']['cover_url']);
        self::assertSame('https://is1.example/a/600x600bb.jpg', $data['history'][0]['cover_url']);
    }

    public function testTitlesWithoutArtistHiddenTitlesAndSwitchedOffSearchAreSkipped(): void
    {
        $this->createStation('visador');
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('player.title_ignore_patterns', ['jingle'], null);
        $this->titleChanged('', 'Nachrichten', '12:00:00');
        $this->titleChanged('Visador', 'Jingle 4', '12:01:00');
        self::assertSame([], $this->requested());

        $settings->set('player.cover_source', 'off', null);
        $this->titleChanged('Santiano', 'Frei wie der Wind', '12:04:00');
        self::assertSame([], $this->requested());
    }

    /** Die Antwort an den Player wartet nie auf die Bilddatenbank. */
    public function testPlayerAnswerDoesNotSearch(): void
    {
        $station = $this->createStation('visador');
        $this->titleChanged('Santiano', 'Frei wie der Wind', '12:04:00');
        $data = $this->service(NowPlaying::class)->for($this->fresh($station), 5, false);
        self::assertSame('Frei wie der Wind', $data['track']['title']);
        self::assertNull($data['track']['cover_url']);
        self::assertSame(0, $this->em()->getRepository(CoverArt::class)->count([]));
    }

    public function testOutageIsRetriedUpToTheConfiguredNumberOfAttempts(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('player.cover_retry_seconds', 60, null);
        $settings->set('player.cover_attempts', 2, null);
        $clock = new MockClock('2026-12-19 12:00:00');
        $handler = $this->handler([new MockResponse('', ['error' => 'Idle timeout reached']), new MockResponse('Wartung', ['http_code' => 503])], $clock);

        $handler(new FindCoverMessage('Unheilig', 'Wunderschön'));
        $sent = $this->transport()->getSent();
        self::assertCount(1, $sent);
        $again = $sent[0]->getMessage();
        self::assertInstanceOf(FindCoverMessage::class, $again);
        self::assertSame(2, $again->attempt);
        self::assertSame(60_000, $sent[0]->last(DelayStamp::class)?->getDelay());

        $this->transport()->reset();
        $clock->modify('+60 seconds');
        $handler($again);
        self::assertSame(2, $this->searches);
        self::assertSame([], $this->requested(), 'Nach dem letzten Versuch ist Schluss.');
    }

    public function testMissingCoverIsNotRetried(): void
    {
        $handler = $this->handler([new MockResponse('{"results":[]}', ['response_headers' => ['content-type' => 'application/json']])], new MockClock());
        $handler(new FindCoverMessage('Unbekannt', 'Nirgends'));
        self::assertSame([], $this->requested());
    }

    private function titleChanged(string $artist, string $title, string $time): void
    {
        $this->service(EventHandler::class)->handle('visador', 'metadata', new \DateTimeImmutable('2026-12-19 '.$time), ['artist' => $artist, 'title' => $title]);
    }

    /** @return list<array{string, string, int}> */
    private function requested(): array
    {
        $requested = [];
        foreach ($this->transport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof FindCoverMessage) {
                $requested[] = [$message->artist, $message->title, $message->attempt];
            }
        }

        return $requested;
    }

    private function transport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private static function cover(string $name): MockResponse
    {
        return new MockResponse(json_encode(['results' => [['artworkUrl100' => 'https://is1.example/'.$name.'/100x100bb.jpg']]], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
    }

    /** @param list<MockResponse> $responses */
    private function handler(array $responses, MockClock $clock): FindCoverHandler
    {
        $client = new MockHttpClient(function () use (&$responses): MockResponse {
            ++$this->searches;

            return array_shift($responses) ?? new MockResponse('', ['error' => 'keine Antwort vorgesehen']);
        });
        $settings = $this->service(SettingsRegistry::class);
        $covers = new CoverLookup($this->em(), $client, $settings, $clock, new NullLogger(), new ArrayAdapter());

        return new FindCoverHandler($covers, $settings, $this->service(MessageBusInterface::class));
    }
}
