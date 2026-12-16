<?php

declare(strict_types=1);

namespace App\Tests\Sound;

use App\Live\Application\ListenerSampler;
use App\Live\Application\LiveSnapshot;
use App\Live\Domain\ListenerSample;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\AuditRecorder;
use App\Sound\Application\QuietestTime;
use App\Sound\Application\SoundPlans;
use App\Sound\Application\SoundService;
use App\Sound\Domain\SoundSwitchPlan;
use App\Stations\Domain\Station;
use App\Tests\Live\LiveTestCase;
use App\Tests\Support\FakeSoundAgent;
use Psr\Log\NullLogger;

final class SoundPlansTest extends LiveTestCase
{
    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        FakeSoundAgent::reset();
        $this->station = $this->createStation('wismar', 'wismar.fm');
    }

    private function settings(): SettingsRegistry
    {
        return $this->service(SettingsRegistry::class);
    }

    private function sampler(): ListenerSampler
    {
        return new ListenerSampler($this->em(), $this->poller([]), $this->settings(), $this->clock);
    }

    private function plans(): SoundPlans
    {
        return new SoundPlans($this->em(), $this->service(SoundService::class), $this->sampler(), new QuietestTime($this->em(), $this->settings()), $this->service(AuditRecorder::class), $this->settings(), $this->clock, new NullLogger());
    }

    /** Live-Daten im Cache, wie LivePoller sie ablegt. */
    private function live(int $listeners, int $ageSeconds = 0): void
    {
        $snapshot = new LiveSnapshot(['mp3' => $listeners], $listeners, $listeners, '2026-12-16', true, null, null, false, 'running', 0, $this->clock->now()->modify(sprintf('-%d seconds', $ageSeconds)));
        $item = $this->cache()->getItem('live.wismar');
        $item->set($snapshot->toArray());
        $this->cache()->save($item);
    }

    private function plan(bool $enabled, string $mode, ?string $runAt = null, ?string $start = null, ?string $end = null, string $onDeadline = SoundSwitchPlan::ON_DEADLINE_RUN, bool $early = true): SoundSwitchPlan
    {
        $time = static fn (?string $t): ?\DateTimeImmutable => $t === null ? null : new \DateTimeImmutable('2026-12-16 '.$t);
        $plan = new SoundSwitchPlan($this->station, $enabled, $mode, $time($runAt), $time($start), $time($end), $onDeadline, $early, 'Test', $this->clock->now());
        $this->em()->persist($plan);
        $this->em()->flush();

        return $plan;
    }

    public function testSamplesOnlyFreshLiveDataInTheSetInterval(): void
    {
        $this->settings()->set('planning.sample_interval_minutes', 10, null);
        $this->live(7, 5);
        self::assertSame(1, $this->sampler()->sample());

        $this->clock->sleep(9 * 60);
        $this->live(3);
        self::assertSame(0, $this->sampler()->sample(), 'Vor Ablauf des Abstands entsteht keine Probe.');

        $this->clock->sleep(60);
        $this->live(3, 21);
        self::assertSame(0, $this->sampler()->sample(), 'Veraltete Live-Daten (älter als zwei Abfrageabstände) ergeben keine Probe.');
        $this->live(3);
        self::assertSame(1, $this->sampler()->sample());

        $samples = $this->em()->getRepository(ListenerSample::class)->findBy([], ['sampledAt' => 'ASC']);
        self::assertSame([7, 3], array_map(static fn (ListenerSample $s): int => $s->listeners(), $samples));
    }

    public function testOldSamplesAreRemoved(): void
    {
        $this->settings()->set('planning.history_days', 7, null);
        $this->em()->persist(new ListenerSample($this->station, $this->clock->now()->modify('-8 days'), 5));
        $this->em()->persist(new ListenerSample($this->station, $this->clock->now()->modify('-6 days'), 5));
        $this->em()->flush();
        $this->sampler()->sample();

        self::assertCount(1, $this->em()->getRepository(ListenerSample::class)->findAll());
    }

    public function testQuietestTimeUsesSameWeekdayOnceEnoughDaysExist(): void
    {
        $this->settings()->set('planning.min_history_days', 2, null);
        // 16.12.2026 ist ein Mittwoch. Mittwochs um 3 Uhr ist es ruhig, an anderen Tagen um 4 Uhr.
        foreach (['2026-12-02', '2026-12-09'] as $day) {
            $this->sample($day.' 03:00', 1);
            $this->sample($day.' 04:00', 20);
        }
        foreach (['2026-12-07', '2026-12-08', '2026-12-10'] as $day) {
            $this->sample($day.' 03:00', 50);
            $this->sample($day.' 04:00', 2);
        }
        $quietest = new QuietestTime($this->em(), $this->settings());

        $suggestion = $quietest->suggest($this->station, new \DateTimeImmutable('2026-12-16 02:30'), new \DateTimeImmutable('2026-12-16 04:30'));
        self::assertNotNull($suggestion);
        self::assertSame('03:00', $suggestion['at']->format('H:i'));
        self::assertSame(QuietestTime::BASIS_WEEKDAY, $suggestion['basis']);
        self::assertEquals(1.0, $suggestion['expected_listeners']);

        $this->settings()->set('planning.min_history_days', 3, null);
        $suggestion = $quietest->suggest($this->station, new \DateTimeImmutable('2026-12-16 02:30'), new \DateTimeImmutable('2026-12-16 04:30'));
        self::assertNotNull($suggestion);
        self::assertSame(QuietestTime::BASIS_ALL_DAYS, $suggestion['basis'], 'Zu wenige Mittwoche: Mittel über alle Tage.');
        self::assertSame('04:00', $suggestion['at']->format('H:i'));
    }

    public function testNoHistoryMeansNoSuggestion(): void
    {
        self::assertNull((new QuietestTime($this->em(), $this->settings()))->suggest($this->station, new \DateTimeImmutable('2026-12-16 12:00'), new \DateTimeImmutable('2026-12-16 18:00')));
    }

    public function testStaleLiveDataNeverCountsAsNobodyListening(): void
    {
        $this->settings()->set('planning.idle_seconds', 30, null);
        $plan = $this->plan(true, SoundSwitchPlan::MODE_NO_LISTENERS, null, '09:00', '23:00');

        $this->live(0, 600);
        for ($i = 0; $i < 5; ++$i) {
            $this->plans()->run();
            $this->clock->sleep(20);
        }
        self::assertTrue($plan->isPending(), 'Veraltete Daten mit 0 Hörern lösen nichts aus.');
        self::assertNull($plan->zeroSince());

        $this->live(0);
        $this->plans()->run();
        self::assertTrue($plan->isPending(), 'Gerade erst 0 Hörer: noch keine planning.idle_seconds.');
        $this->clock->sleep(31);
        $this->live(0);
        self::assertSame(1, $this->plans()->run());
        self::assertSame(SoundSwitchPlan::STATUS_DONE, $plan->status());
        self::assertTrue($this->station->isSoundEnabled());
        self::assertSame(0, $plan->toArray()['listeners_at_execution']);
        self::assertSame('apply', FakeSoundAgent::call(0)[0]);
        self::assertTrue(FakeSoundAgent::call(0)[2]['active']);
    }

    public function testListenersResetTheIdleTime(): void
    {
        $this->settings()->set('planning.idle_seconds', 60, null);
        $plan = $this->plan(true, SoundSwitchPlan::MODE_NO_LISTENERS, null, '09:00', '23:00');
        $this->live(0);
        $this->plans()->run();
        $this->clock->sleep(40);
        $this->live(2);
        $this->plans()->run();
        $this->clock->sleep(40);
        $this->live(0);
        $this->plans()->run();
        self::assertTrue($plan->isPending());
    }

    public function testDeadlineRunsOrDiscards(): void
    {
        $run = $this->plan(true, SoundSwitchPlan::MODE_NO_LISTENERS, null, '09:00', '10:00');
        $this->live(5);
        $this->plans()->run();
        self::assertSame(SoundSwitchPlan::STATUS_DONE, $run->status());
        self::assertStringContainsString('Frist erreicht', (string) $run->outcome());

        $this->station->setSoundEnabled(false);
        $cancel = $this->plan(true, SoundSwitchPlan::MODE_NO_LISTENERS, null, '09:00', '10:00', SoundSwitchPlan::ON_DEADLINE_CANCEL);
        $this->plans()->run();
        self::assertSame(SoundSwitchPlan::STATUS_EXPIRED, $cancel->status());
        self::assertFalse($this->station->isSoundEnabled());
    }

    public function testAtAndQuietestRunOnTimeAndQuietestEarlyWhenEmpty(): void
    {
        $at = $this->plan(true, SoundSwitchPlan::MODE_AT, '10:05');
        $this->live(9);
        $this->plans()->run();
        self::assertTrue($at->isPending());
        $this->clock->sleep(300);
        $this->live(9);
        $this->plans()->run();
        self::assertSame(SoundSwitchPlan::STATUS_DONE, $at->status());
        self::assertSame(9, $at->toArray()['listeners_at_execution']);

        $this->settings()->set('planning.idle_seconds', 0, null);
        $quiet = $this->plan(false, SoundSwitchPlan::MODE_QUIETEST, '15:00', '10:00', '16:00');
        $this->live(0);
        $this->plans()->run();
        self::assertSame(SoundSwitchPlan::STATUS_DONE, $quiet->status());
        self::assertStringContainsString('Früher umgestellt', (string) $quiet->outcome());
        self::assertFalse($this->station->isSoundEnabled());
    }

    private function sample(string $at, int $listeners): void
    {
        $this->em()->persist(new ListenerSample($this->station, new \DateTimeImmutable($at), $listeners));
        $this->em()->flush();
    }
}
