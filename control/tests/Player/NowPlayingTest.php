<?php

declare(strict_types=1);

namespace App\Tests\Player;

use App\Encoder\Domain\TrackPlay;
use App\Player\Application\NowPlaying;
use App\Player\Application\TitleFilter;
use App\Programme\Application\ShowSchedule;
use App\Programme\Domain\Show;
use App\Programme\Domain\ShowSlot;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeSoundAgent;
use App\Live\Application\LivePoller;
use App\Player\Application\CoverLookup;
use App\Sound\Application\SoundAgent;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;

final class NowPlayingTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Cover-Suche aus, damit kein Test nach außen fragt.
        $this->service(SettingsRegistry::class)->set('player.cover_source', 'off', null);
    }

    private function nowPlaying(?MockClock $clock = null): NowPlaying
    {
        $settings = $this->service(SettingsRegistry::class);
        $clock ??= new MockClock('2026-12-19 21:10:00');
        /** @var LivePoller $poller */
        $poller = $this->service(LivePoller::class);
        /** @var SoundAgent $sound */
        $sound = $this->service(SoundAgent::class);
        /** @var CacheItemPoolInterface $cache */
        $cache = $this->service(CacheItemPoolInterface::class);

        return new NowPlaying($this->em(), $poller, $settings, new CoverLookup($this->em(), new MockHttpClient(), $settings, $clock, new NullLogger(), $cache), $sound, $cache, $clock, new TitleFilter($settings), new ShowSchedule($this->em()));
    }

    /** @param list<array{string, string}> $titles */
    private function play(Station $station, array $titles, bool $lastRunning = true): void
    {
        $previous = null;
        foreach ($titles as [$time, $raw]) {
            $at = new \DateTimeImmutable('2026-12-19 '.$time);
            $previous?->end($at);
            [$artist, $title] = array_pad(explode(' - ', $raw, 2), 2, null);
            $previous = new TrackPlay($station, $at, $raw, $title === null ? null : $artist, $title, []);
            $this->em()->persist($previous);
        }
        if (!$lastRunning) {
            $previous?->end(new \DateTimeImmutable('2026-12-19 23:00'));
        }
        $this->em()->flush();
    }

    public function testCurrentTrackAndHistory(): void
    {
        $station = $this->createStation();
        $this->play($station, [['20:52', 'Peter Schilling - Major Tom'], ['20:56', 'The Weeknd - Blinding Lights'], ['21:04', 'Fleetwood Mac - Dreams']]);
        $data = $this->nowPlaying()->for($station, 2, false);
        self::assertSame('Visador Radio', $data['station']['name']);
        self::assertSame(['artist' => 'Fleetwood Mac', 'title' => 'Dreams'], array_intersect_key($data['track'], ['artist' => 1, 'title' => 1]));
        self::assertSame(['Blinding Lights', 'Major Tom'], array_column($data['history'], 'title'));
        self::assertNull($data['listeners']);
    }

    /** Issue 180: Zur vollen Stunde wechselt die Sendung mit der nächsten Abfrage. */
    public function testShowChangesOnTheHour(): void
    {
        $station = $this->createStation();
        // Samstag, 19.12.2026.
        foreach (['Bundesliga' => ['18:00', '21:00'], 'Tanzabend' => ['21:00', '01:00']] as $name => [$start, $end]) {
            $show = new Show($station, $name, 'Nur für den öffentlichen Plan', new \DateTimeImmutable());
            $show->replaceSlots([new ShowSlot($show, 6, $start, $end)]);
            $this->em()->persist($show);
        }
        $this->em()->flush();
        $clock = new MockClock('2026-12-19 20:59:59', 'Europe/Berlin');
        $data = $this->nowPlaying($clock)->for($station, 1, false);
        self::assertSame(['name' => 'Bundesliga', 'start' => '2026-12-19T18:00:00+01:00', 'end' => '2026-12-19T21:00:00+01:00'], $data['show']);
        self::assertSame(['name' => 'Tanzabend', 'start' => '2026-12-19T21:00:00+01:00', 'end' => '2026-12-20T01:00:00+01:00'], $data['next_show']);

        $clock->sleep(1);
        $data = $this->nowPlaying($clock)->for($station, 1, false);
        self::assertSame('Tanzabend', $data['show']['name']);
        self::assertNull($data['next_show'], 'In den nächsten 24 Stunden kommt keine weitere');

        $this->service(SettingsRegistry::class)->set('player.next_show_hours', 168, null);
        self::assertSame('Bundesliga', $this->nowPlaying($clock)->for($station, 1, false)['next_show']['name'], 'Vorschau über eine Woche');
    }

    public function testStationWithoutScheduleHasNoShow(): void
    {
        $data = $this->nowPlaying()->for($this->createStation(), 1, false);
        self::assertSame([null, null], [$data['show'], $data['next_show']]);
    }

    public function testNoTitleGivesStationOnly(): void
    {
        $station = $this->createStation();
        $this->service(SettingsRegistry::class)->set('player.title_ignore_patterns', [' - live'], null);
        $this->play($station, [['21:00', 'Visador Radio - Live']]);
        $data = $this->nowPlaying()->for($station, 5, false);
        self::assertNull($data['track']);
        self::assertSame([], $data['history']);
        self::assertSame('Visador Radio', $data['station']['name']);
    }

    /** Issue 201: Ausgeblendete Titel zählten auf den Verlauf und machten ihn kürzer als eingestellt. */
    public function testHiddenTitlesDoNotShortenTheHistory(): void
    {
        $station = $this->createStation();
        $this->service(SettingsRegistry::class)->set('player.title_ignore_patterns', ['jingle'], null);
        $this->play($station, [
            ['20:40', 'A - Eins'], ['20:44', 'B - Zwei'], ['20:48', 'Jingle 1'], ['20:49', 'Jingle 2'], ['20:50', 'Jingle 3'],
            ['20:51', 'C - Drei'], ['20:55', 'Jingle 4'], ['20:56', 'D - Vier'],
        ]);
        $data = $this->nowPlaying()->for($station, 2, false);
        self::assertSame('Vier', $data['track']['title']);
        self::assertSame(['Drei', 'Zwei'], array_column($data['history'], 'title'));
    }

    public function testSearchForVisibleTitlesEndsAtTheConfiguredCount(): void
    {
        $station = $this->createStation();
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('player.title_ignore_patterns', ['jingle'], null);
        $titles = [['19:00', 'A - Eins']];
        for ($i = 0; $i < 14; ++$i) {
            $titles[] = [\sprintf('20:%02d', $i), 'Jingle '.$i];
        }
        $this->play($station, $titles);
        self::assertSame(['Eins'], array_column($this->nowPlaying()->for($station, 3, false)['history'], 'title'));
        $settings->set('player.history_scan', 10, null);
        self::assertSame([], $this->nowPlaying()->for($station, 3, false)['history']);
    }

    public function testEndedTrackIsHistoryOnly(): void
    {
        $station = $this->createStation();
        $this->play($station, [['21:00', 'Fleetwood Mac - Dreams']], false);
        $data = $this->nowPlaying()->for($station, 5, true);
        self::assertNull($data['track']);
        self::assertSame('Dreams', $data['history'][0]['title']);
        self::assertSame(0, $data['listeners']);
    }

    public function testTitleWithoutArtist(): void
    {
        $station = $this->createStation();
        $this->play($station, [['21:00', 'Nachrichten']]);
        $track = $this->nowPlaying()->for($station, 5, false)['track'];
        self::assertNull($track['artist']);
        self::assertSame('Nachrichten', $track['title']);
        self::assertNull($track['cover_url']);
    }

    public function testLevelsFromAirMeterAreCached(): void
    {
        $station = $this->createStation();
        FakeSoundAgent::$meters = ['air' => ['peak' => -1.24, 'momentary' => -14.06]];
        $now = $this->nowPlaying();
        $levels = $now->levels($station);
        self::assertSame(-1.2, $levels['peak']);
        self::assertSame(-14.1, $levels['momentary']);
        FakeSoundAgent::$meters = ['air' => ['peak' => -30.0, 'momentary' => -40.0]];
        self::assertSame(-1.2, $now->levels($station)['peak'], 'Innerhalb von player.levels_cache_ms aus dem Zwischenspeicher');
    }

    public function testLevelsCacheExpiresAfterSetting(): void
    {
        $station = $this->createStation();
        $this->service(SettingsRegistry::class)->set('player.levels_cache_ms', 200, null);
        $clock = new MockClock('2026-12-19 21:10:00');
        $now = $this->nowPlaying($clock);
        FakeSoundAgent::$meters = ['air' => ['peak' => -1.0, 'momentary' => -14.0]];
        $now->levels($station);
        FakeSoundAgent::$meters = ['air' => ['peak' => -6.0, 'momentary' => -20.0]];
        $clock->modify('+250 milliseconds');
        self::assertSame(-6.0, $now->levels($station)['peak']);
    }

    public function testLevelsWhenEncoderSilent(): void
    {
        $station = $this->createStation('luebeck', 'Radio Lübeck');
        FakeSoundAgent::$meters = ['input' => ['momentary' => -14.0]];
        $levels = $this->nowPlaying()->levels($station);
        self::assertNull($levels['peak']);
        self::assertNull($levels['momentary']);
    }
}
