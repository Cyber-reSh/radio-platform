<?php

declare(strict_types=1);

namespace App\Tests\Recordings;

use App\Recordings\Application\RecordingPlan;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;

final class RecordingPlanTest extends ApiTestCase
{
    private function plan(): RecordingPlan
    {
        return new RecordingPlan($this->em(), $this->service(SettingsRegistry::class));
    }

    private function chosen(Station $station): ?string
    {
        return $this->plan()->stream($station)?->template()->slug();
    }

    public function testChoosesMp3AndFallsBackToTheClosestStream(): void
    {
        $station = $this->createStation();
        self::assertSame('mp3', $this->chosen($station));

        $station->configureRecording(true, 'aac-low', null);
        self::assertSame('aac-low', $this->chosen($station));

        // Ist der gewählte Stream aus, läuft der Mitschnitt mit dem passendsten weiter.
        $station->stream('aac-low')?->setEnabled(false);
        self::assertSame('mp3', $this->chosen($station));
        $station->stream('mp3')?->setEnabled(false);
        self::assertSame('aac-high', $this->chosen($station));
        $station->stream('aac-high')?->setEnabled(false);
        self::assertNull($this->chosen($station));
    }

    public function testPreferredBitrateFollowsTheSetting(): void
    {
        $station = $this->createStation();
        $station->stream('mp3')?->setEnabled(false);
        $this->service(SettingsRegistry::class)->set('recording.preferred_kbps', 64, null);

        self::assertSame('aac-low', $this->chosen($station));
    }

    public function testDaysFollowTheStationWithinTheLimitOfTheOperator(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $station = $this->createStation();
        self::assertSame(42, $this->plan()->days($station));

        $station->configureRecording(true, null, 90);
        self::assertSame(90, $this->plan()->days($station));

        $settings->set('recording.max_days', 60, null);
        self::assertSame(60, $this->plan()->days($station));
    }

    public function testSwitchedOffStationsAreOnlyCleanedUp(): void
    {
        $on = $this->createStation('visador');
        $on->configureRecording(true, null, 7);
        $off = $this->createStation('wismar', 'Wismar');
        $stopped = $this->createStation('luebeck', 'Lübeck');
        $stopped->configureRecording(true, null, null);
        $stopped->setEnabled(false);
        $this->em()->flush();

        $targets = $this->plan()->load();

        self::assertSame('/visador/mp3', $targets[$on->id()->toRfc4122()]->mount);
        self::assertSame(7, $targets[$on->id()->toRfc4122()]->days);
        self::assertNull($targets[$off->id()->toRfc4122()]->mount);
        self::assertNull($targets[$stopped->id()->toRfc4122()]->mount);
        self::assertCount(3, $targets);
    }
}
