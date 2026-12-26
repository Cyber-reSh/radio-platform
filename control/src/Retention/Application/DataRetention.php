<?php

declare(strict_types=1);

namespace App\Retention\Application;

use App\Encoder\Domain\SourceEvent;
use App\Settings\Application\SettingsRegistry;
use App\Stats\Infrastructure\SessionPartitions;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Täglicher Aufräumlauf: löscht, was älter ist als die Frist unter „retention.…“. IP-Adressen abgelehnter Anmeldungen
 * gehen früher als die Ereignisse selbst. Zeilen, aus denen die Plattform einen Zustand liest, bleiben unabhängig von
 * ihrem Alter: das letzte Ereignis jeder Art je Sender, der laufende Titel und die letzte Mail jeder Art.
 *
 * Hörerproben, gescheiterte Lieferungen und die Schlüssel der Hörer räumen ihre eigenen Aufgaben auf.
 */
final readonly class DataRetention
{
    /** Warteschlange für endgültig gescheiterte Nachrichten (config/packages/messenger.yaml). */
    private const FAILED_QUEUE = 'failed';

    public function __construct(
        private Connection $db,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private SessionPartitions $partitions,
        private LoggerInterface $logger,
    ) {
    }

    /** @return array<string, int> Zahl der entfernten Zeilen je Bereich, nur Bereiche mit Treffern */
    public function run(): array
    {
        $removed = [
            'Adressen abgelehnter Anmeldungen' => $this->execute(
                "UPDATE source_events SET data = data - 'address' WHERE occurred_at < ? AND jsonb_exists(data, 'address')", 'retention.source_address_days'),
            'Ereignisse der Zuspielung' => $this->sourceEvents('NOT IN', 'retention.source_event_days') + $this->sourceEvents('IN', 'retention.source_state_days'),
            'gespielte Titel' => $this->execute('DELETE FROM track_plays WHERE started_at < ? AND ended_at IS NOT NULL', 'retention.track_play_days'),
            'Cover' => $this->execute('DELETE FROM cover_art WHERE looked_up_at < ?', 'retention.cover_days'),
            'Einträge im Protokoll' => $this->execute('DELETE FROM audit_events WHERE created_at < ?', 'retention.audit_days'),
            'Links zum Zurücksetzen' => $this->execute('DELETE FROM password_resets WHERE expires_at < ?', 'retention.password_reset_days'),
            'Anmeldelinks' => $this->execute('DELETE FROM login_links WHERE expires_at < ?', 'retention.login_link_days'),
            'Links aus Monatsmails' => $this->execute('DELETE FROM report_shares WHERE by_mail AND expires_at < ?', 'retention.report_mail_link_days'),
            'Einladungen' => $this->execute('DELETE FROM invitations WHERE COALESCE(accepted_at, expires_at) < ?', 'retention.invitation_days'),
            'verschickte Alarme' => $this->execute(
                'DELETE FROM alerts_sent a WHERE sent_at < ? AND EXISTS (SELECT 1 FROM alerts_sent n WHERE n.station_id = a.station_id AND n.kind = a.kind AND n.sent_at > a.sent_at)', 'retention.alert_days')
                + $this->execute('DELETE FROM backup_alerts a WHERE sent_at < ? AND EXISTS (SELECT 1 FROM backup_alerts n WHERE n.sent_at > a.sent_at)', 'retention.alert_days')
                + $this->execute('DELETE FROM ingest_alerts a WHERE sent_at < ? AND EXISTS (SELECT 1 FROM ingest_alerts n WHERE n.sent_at > a.sent_at)', 'retention.alert_days')
                + $this->execute('DELETE FROM recording_alerts a WHERE sent_at < ? AND EXISTS (SELECT 1 FROM recording_alerts n WHERE n.sent_at > a.sent_at)', 'retention.alert_days'),
            'einzelne Verbindungen' => $this->execute('DELETE FROM stats_connections WHERE ended_at < ?', 'retention.connection_days'),
            'gescheiterte Aufgaben' => $this->failedMessages(),
            // Sitzungen der Zuschauer bleiben so viele ganze Monate wie die der Hörer.
            'Sitzungen der Zuschauer' => (int) $this->db->executeStatement('DELETE FROM stats_video_sessions WHERE ended_at < ?', [
                $this->clock->now()->modify('first day of this month')->setTime(0, 0)->modify(\sprintf('-%d months', $this->settings->int('retention.session_months')))->format('Y-m-d H:i:sP'),
            ]),
            'Monate mit Hörsitzungen' => \count($this->partitions->dropBefore($this->clock->now()->modify('first day of this month')->modify(\sprintf('-%d months', $this->settings->int('retention.session_months'))))),
        ];
        $removed = array_filter($removed);
        if ($removed !== []) {
            $this->logger->info('Aufgeräumt nach den Fristen unter „Aufbewahrung“: '.implode(', ', array_map(static fn (string $what, int $n): string => $n.' '.$what, array_keys($removed), $removed)).'.');
        }

        return $removed;
    }

    /** Das jeweils letzte Ereignis einer Art bleibt: Daran erkennt die Plattform den Zustand der Quelle. */
    private function sourceEvents(string $operator, string $setting): int
    {
        return (int) $this->db->executeStatement(
            'DELETE FROM source_events e WHERE occurred_at < ? AND type '.$operator.' (?)
                AND EXISTS (SELECT 1 FROM source_events n WHERE n.station_id = e.station_id AND n.type = e.type AND n.occurred_at > e.occurred_at)',
            [$this->cutoff($setting)->format('Y-m-d H:i:sP'), SourceEvent::STATE_TYPES],
            [1 => ArrayParameterType::STRING],
        );
    }

    private function execute(string $sql, string $setting): int
    {
        return (int) $this->db->executeStatement($sql, [$this->cutoff($setting)->format('Y-m-d H:i:sP')]);
    }

    /** Die Tabelle legt Symfony erst mit der ersten Nachricht an; ihre Zeiten stehen in UTC ohne Zone. */
    private function failedMessages(): int
    {
        if ($this->db->fetchOne("SELECT to_regclass('messenger_messages')") === null) {
            return 0;
        }

        return (int) $this->db->executeStatement(
            'DELETE FROM messenger_messages WHERE queue_name = ? AND created_at < ?',
            [self::FAILED_QUEUE, $this->cutoff('retention.failed_message_days')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );
    }

    private function cutoff(string $setting): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('-%d days', $this->settings->int($setting)));
    }
}
