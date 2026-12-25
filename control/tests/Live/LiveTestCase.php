<?php

declare(strict_types=1);

namespace App\Tests\Live;

use App\Alerts\Application\SourceDownCheck;
use App\Edges\Application\EdgeListeners;
use App\Encoder\Application\SourceState;
use App\Encoder\Domain\SourceEvent;
use App\Encoder\Domain\TrackPlay;
use App\Live\Application\LivePoller;
use App\Player\Application\CoverLookup;
use App\Recordings\Application\RecorderStatus;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

abstract class LiveTestCase extends ApiTestCase
{
    protected MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-16 10:00:00', 'Europe/Berlin');
        $this->cache()->clear();
    }

    protected function cache(): CacheItemPoolInterface
    {
        /** @var CacheItemPoolInterface $cache */
        $cache = $this->service(CacheItemPoolInterface::class);

        return $cache;
    }

    /**
     * @param list<string|\Throwable> $icecast Antworten von Icecast der Reihe nach (JSON oder Fehler)
     * @param list<string|\Throwable> $agent Antworten des Agents der Reihe nach
     */
    protected function poller(array $icecast, array $agent = ['[]'], ?RecorderStatus $recorder = null): LivePoller
    {
        $icecastQueue = $icecast;
        $agentQueue = $agent;
        $client = new MockHttpClient(static function (string $method, string $url) use (&$icecastQueue, &$agentQueue): MockResponse {
            $next = str_ends_with($url, '/status-json.xsl') ? array_shift($icecastQueue) : array_shift($agentQueue);
            if ($next instanceof \Throwable || $next === null) {
                return new MockResponse('', ['error' => 'keine Verbindung']);
            }

            return new MockResponse($next, ['response_headers' => ['content-type' => 'application/json']]);
        });
        /** @var PlatformConfig $platform */
        $platform = $this->service(PlatformConfig::class);

        /** @var SettingsRegistry $settings */
        $settings = $this->service(SettingsRegistry::class);

        return new LivePoller($this->em(), $client, $this->cache(), $platform, $this->clock, new NullLogger(), $settings, $this->service(SourceState::class), $this->service(SourceDownCheck::class), $this->service(CoverLookup::class), $recorder ?? new RecorderStatus('', $settings), $this->service(EdgeListeners::class));
    }

    protected function icecastFixture(): string
    {
        return (string) file_get_contents(__DIR__.'/../Fixtures/icecast-status.json');
    }

    /** @param list<array{string, string}> $titles Uhrzeit und Rohtitel */
    protected function playTitles(Station $station, array $titles): void
    {
        $em = $this->em();
        $previous = null;
        foreach ($titles as [$time, $raw]) {
            $at = new \DateTimeImmutable('2026-12-16 '.$time, new \DateTimeZone('Europe/Berlin'));
            $previous?->end($at);
            [$artist, $title] = array_pad(explode(' - ', $raw, 2), 2, null);
            $previous = new TrackPlay($station, $at, $raw, $artist, $title, []);
            $em->persist($previous);
        }
        $em->flush();
    }

    protected function connectSource(Station $station, bool $connected = true): void
    {
        $this->em()->persist(new SourceEvent($station, $connected ? SourceEvent::CONNECTED : SourceEvent::DISCONNECTED, $this->clock->now(), []));
        $this->em()->flush();
    }

}
