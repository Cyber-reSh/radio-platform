<?php

declare(strict_types=1);

namespace App;

use App\Backup\Infrastructure\CheckBackupMessage;
use App\Delivery\Infrastructure\RecheckDnsMessage;
use App\Edges\Infrastructure\SyncNodeGroupsMessage;
use App\Live\Infrastructure\PollLiveMessage;
use App\Recordings\Infrastructure\CheckRecordingMessage;
use App\Reports\Infrastructure\PlanReportMailsMessage;
use App\Settings\Application\SettingsRegistry;
use App\Sound\Infrastructure\CheckSoundPlansMessage;
use App\Retention\Infrastructure\CleanUpMessage;
use App\Stats\Infrastructure\AggregateStatsMessage;
use App\Stats\Infrastructure\CheckIngestMessage;
use App\Stats\Infrastructure\ClosePeriodsMessage;
use App\Stats\Infrastructure\EnsurePartitionsMessage;
use App\Stats\Infrastructure\UpdateGeoIpMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Wiederkehrende Aufgaben. Der Worker verarbeitet sie über den Transport `scheduler_default`.
 */
#[AsSchedule]
class Schedule implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $cache,
        private SettingsRegistry $settings,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        // Takt im kleinsten erlaubten Abstand; die Handler prüfen die eingestellten Abstände selbst.
        $liveTick = max(1, (int) $this->settings->definition('live.poll_interval_seconds')->min);
        $dnsTick = max(1, (int) $this->settings->definition('delivery.dns_recheck_interval_seconds')->min);
        $planTick = max(1, (int) $this->settings->definition('planning.check_interval_seconds')->min);

        return (new SymfonySchedule())
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
            ->add(RecurringMessage::every(\sprintf('%d seconds', $liveTick), new PollLiveMessage()))
            ->add(RecurringMessage::every(\sprintf('%d seconds', $dnsTick), new RecheckDnsMessage()))
            ->add(RecurringMessage::every(\sprintf('%d seconds', $planTick), new CheckSoundPlansMessage()))
            ->add(RecurringMessage::every(\sprintf('%d seconds', $this->settings->int('stats.aggregate_interval_seconds')), new AggregateStatsMessage()))
            ->add(RecurringMessage::every(\sprintf('%d minutes', $this->settings->int('alerts.backup_check_interval_minutes')), new CheckBackupMessage()))
            ->add(RecurringMessage::every(\sprintf('%d minutes', $this->settings->int('alerts.ingest_check_interval_minutes')), new CheckIngestMessage()))
            ->add(RecurringMessage::every(\sprintf('%d minutes', $this->settings->int('alerts.recording_check_interval_minutes')), new CheckRecordingMessage()))
            ->add(RecurringMessage::every(\sprintf('%d seconds', $this->settings->int('edges.sync_interval_seconds')), new SyncNodeGroupsMessage()))
            ->add(RecurringMessage::every('1 hour', new ClosePeriodsMessage()))
            ->add(RecurringMessage::every(\sprintf('%d minutes', $this->settings->int('reports.mail_check_interval_minutes')), new PlanReportMailsMessage()))
            ->add(RecurringMessage::every('1 day', new EnsurePartitionsMessage()))
            ->add(RecurringMessage::every('1 day', new UpdateGeoIpMessage()))
            ->add(RecurringMessage::every('1 day', new CleanUpMessage()));
    }
}
