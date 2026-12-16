<?php

declare(strict_types=1);

namespace App\Tests\Live;

final class LivePollerTest extends LiveTestCase
{
    public function testPollerStoresListenersPerStreamAndTotal(): void
    {
        $visador = $this->createStation('visador');
        $this->createStation('wismar', 'wismar.fm');
        $this->connectSource($visador);
        $this->playTitles($visador, [['09:58:00', 'Mötley Crüe - Dr. Feelgood']]);

        $this->poller([$this->icecastFixture()], ['[{"station":"visador","hash":"x","state":"running","restarts":2,"last_exit":null}]'])->poll();

        $live = $this->poller([])->snapshot('visador');
        self::assertNotNull($live);
        self::assertSame(7, $live->listeners['mp3']);
        self::assertSame(3, $live->listeners['aac-high']);
        self::assertSame(0, $live->listeners['aac-low']);
        self::assertSame(10, $live->listenersTotal);
        self::assertTrue($live->sourceConnected);
        self::assertSame('Mötley Crüe - Dr. Feelgood', $live->currentTitle);
        self::assertSame('running', $live->encoderState);
        self::assertSame(2, $live->encoderRestarts);
        self::assertEquals($this->clock->now(), $live->updatedAt);

        $wismar = $this->poller([])->snapshot('wismar');
        self::assertSame(11, $wismar?->listenersTotal);
        self::assertSame('stopped', $wismar->encoderState, 'Ein Sender, den der Agent nicht kennt, gilt als gestoppt.');
        self::assertFalse($wismar->sourceConnected);
    }

    public function testPeakTodayKeepsMaximum(): void
    {
        $this->createStation('visador');
        $low = '{"icestats":{"source":{"listenurl":"http://icecast:8000/visador/mp3","listeners":2}}}';
        $poller = $this->poller([$this->icecastFixture(), $low, $low], ['[]', '[]', '[]']);

        $poller->poll();
        $this->clock->modify('+1 hour');
        $poller->poll();
        self::assertSame(2, $poller->snapshot('visador')?->listenersTotal);
        self::assertSame(10, $poller->snapshot('visador')->peakToday, 'Die Spitze des Tages bleibt stehen.');

        $this->clock->modify('2026-12-17 00:05:00');
        $poller->poll();
        self::assertSame(2, $poller->snapshot('visador')?->peakToday, 'Am neuen Tag beginnt die Spitze von vorn.');
    }

    public function testLastStateStaysWhenIcecastAndAgentAreDown(): void
    {
        $this->createStation('visador');
        $poller = $this->poller([$this->icecastFixture(), new \RuntimeException('weg')], ['[{"station":"visador","hash":"x","state":"running","restarts":0,"last_exit":null}]', new \RuntimeException('weg')]);
        $poller->poll();
        $first = $poller->snapshot('visador');

        $this->clock->modify('+5 minutes');
        $poller->poll();
        $second = $poller->snapshot('visador');
        self::assertSame(10, $second?->listenersTotal);
        self::assertSame('running', $second->encoderState);
        self::assertEquals($first?->updatedAt, $second->updatedAt, 'updated_at zeigt das Alter des letzten Stands.');
    }

    public function testSingleSourceObjectFromIcecastIsRead(): void
    {
        $this->createStation('visador');
        $poller = $this->poller(['{"icestats":{"source":{"listenurl":"http://icecast:8000/visador/aac-low","listeners":4}}}']);
        $poller->poll();
        self::assertSame(4, $poller->snapshot('visador')?->listeners['aac-low']);
    }
}
