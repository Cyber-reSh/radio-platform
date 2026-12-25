<?php

declare(strict_types=1);

namespace App\Tests\Encoder;

use App\Encoder\Application\EventHandler;
use App\Encoder\Application\SourceState;
use App\Encoder\Domain\SourceEvent;
use App\Encoder\Domain\TrackPlay;
use App\Shared\Application\ApiException;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;

/** Meldungen der Reservequelle und des Wechsels auf Sendung (Issue 176). */
final class ReserveEventsTest extends ApiTestCase
{
    private const START = 1_797_000_000;
    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
        $this->station->configureReserve(Station::RESERVE_PULL, 'https://example.org/reserve.mp3');
        $this->em()->flush();
    }

    /** @param array<mixed> $data */
    private function event(string $type, int $second, array $data = []): void
    {
        $this->service(EventHandler::class)->handle('visador', $type, new \DateTimeImmutable('@'.(self::START + $second)), $data);
    }

    private function state(): SourceState
    {
        return $this->service(SourceState::class);
    }

    private function runningTitle(): ?string
    {
        $play = $this->em()->getRepository(TrackPlay::class)->findOneBy(['endedAt' => null]);

        return $play instanceof TrackPlay ? $play->display() : null;
    }

    public function testWithoutReserveTheStateFollowsTheSource(): void
    {
        $this->station->configureReserve(Station::RESERVE_OFF, null);
        self::assertSame(SourceState::RESERVE_OFF, $this->state()->reserve($this->station));
        self::assertSame(SourceState::FALLBACK, $this->state()->onAir($this->station));
        $this->event('source_connected', 0);
        self::assertSame(SourceState::MAIN, $this->state()->onAir($this->station));
        $this->event('silence_started', 40, [['seconds', '30']]);
        self::assertSame(SourceState::FALLBACK, $this->state()->onAir($this->station));
        $this->event('silence_ended', 50);
        self::assertSame(SourceState::MAIN, $this->state()->onAir($this->station));
    }

    public function testStateOfTheReserveIsKnownBeforeItIsNeeded(): void
    {
        $this->event('source_connected', 0);
        self::assertSame(SourceState::RESERVE_DISCONNECTED, $this->state()->reserve($this->station));
        $this->event('reserve_connected', 1);
        $this->event('reserve_silence_ended', 2);
        self::assertSame(SourceState::RESERVE_READY, $this->state()->reserve($this->station));
        $this->event('reserve_silence_started', 60, [['seconds', '30']]);
        self::assertSame(SourceState::RESERVE_SILENT, $this->state()->reserve($this->station));
        $this->event('reserve_disconnected', 61);
        self::assertSame(SourceState::RESERVE_DISCONNECTED, $this->state()->reserve($this->station));

        // Die Zuspielung bleibt davon unberührt.
        self::assertTrue($this->state()->isConnected($this->station));
        self::assertNull($this->state()->silence($this->station));
    }

    /** Der Encoder weiß am besten, was läuft; bis zu seiner ersten Meldung schließt die Steuerung aus den Verbindungen darauf. */
    public function testOnAirComesFromTheEncoder(): void
    {
        self::assertSame(SourceState::FALLBACK, $this->state()->onAir($this->station));
        $this->event('reserve_connected', 0);
        $this->event('reserve_silence_ended', 1);
        self::assertSame(SourceState::RESERVE, $this->state()->onAir($this->station));
        $this->event('source_connected', 2);
        self::assertSame(SourceState::MAIN, $this->state()->onAir($this->station));

        $this->event('on_air', 3, [['source', 'reserve']]);
        self::assertSame(SourceState::RESERVE, $this->state()->onAir($this->station), 'Verbunden, aber noch ohne Ton: Es läuft weiter die Reserve.');
        $this->event('on_air', 4, [['source', 'main']]);
        self::assertSame(SourceState::MAIN, $this->state()->onAir($this->station));

        // Ohne Reservequelle zählt eine alte Meldung nicht mehr.
        $this->event('on_air', 5, [['source', 'reserve']]);
        $this->station->configureReserve(Station::RESERVE_OFF, null);
        self::assertSame(SourceState::MAIN, $this->state()->onAir($this->station));
    }

    public function testChangeBringsTheTitleOfTheNewSource(): void
    {
        $this->event('source_connected', 0);
        $this->event('on_air', 1, [['source', 'main']]);
        $this->event('metadata', 2, [['title', 'Nena - 99 Luftballons']]);
        $this->event('source_disconnected', 60);
        self::assertNull($this->runningTitle());

        $this->event('on_air', 61, [['title', 'Reserve - Erster Titel'], ['source', 'reserve']]);
        self::assertSame('Reserve - Erster Titel', $this->runningTitle());
        $play = $this->em()->getRepository(TrackPlay::class)->findOneBy(['endedAt' => null]);
        self::assertInstanceOf(TrackPlay::class, $play);
        self::assertSame('Erster Titel', $play->title());

        // Meldet die Zuspielung noch einmal, dass sie weg ist, läuft der Titel der Reserve weiter.
        $this->event('source_disconnected', 70);
        self::assertSame('Reserve - Erster Titel', $this->runningTitle());

        $this->event('on_air', 120, [['title', 'Nena - Leuchtturm'], ['source', 'main']]);
        self::assertSame('Nena - Leuchtturm', $this->runningTitle());
        $this->event('on_air', 180, [['source', 'fallback']]);
        self::assertNull($this->runningTitle(), 'Zum Ersatzprogramm gibt es keinen Titel.');
        self::assertCount(3, $this->em()->getRepository(TrackPlay::class)->findAll());
    }

    public function testRepeatedChangeCountsOnce(): void
    {
        $this->event('on_air', 0, [['source', 'fallback']]);
        $this->event('on_air', 0, [['source', 'main']]);
        $this->event('on_air', 0, [['source', 'main']]);
        self::assertCount(2, $this->em()->getRepository(SourceEvent::class)->findBy(['type' => SourceEvent::ON_AIR]));
        $this->event('reserve_connected', 1);
        $this->event('reserve_connected', 1);
        self::assertCount(1, $this->em()->getRepository(SourceEvent::class)->findBy(['type' => SourceEvent::RESERVE_CONNECTED]));
    }

    public function testUnknownSourceOnAirIsRefused(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('„main“, „reserve“ oder „fallback“');
        $this->event('on_air', 0, [['source', 'irgendwas']]);
    }
}
