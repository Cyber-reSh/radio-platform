<?php

declare(strict_types=1);

namespace App\Backup\Application;

use App\Settings\Application\SettingsRegistry;

/**
 * Liest die Zustandsdatei des Dienstes „backup“ (backup/radio-backup.sh) und beurteilt sie. Überfällig ist die Sicherung,
 * wenn seit `alerts.backup_overdue_hours` keine gelungen ist. Das gilt auch, wenn der Dienst gar nichts mehr schreibt.
 */
final readonly class BackupMonitor
{
    private const UNITS = ['B', 'KB', 'MB', 'GB', 'TB'];

    public function __construct(
        private SettingsRegistry $settings,
        private string $enabled,
        private string $statusFile,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled === '1';
    }

    public function report(\DateTimeImmutable $now): BackupReport
    {
        if (!$this->isEnabled()) {
            return new BackupReport(BackupReport::STATE_WARN, 'nicht eingerichtet',
                'Alle Sicherungen liegen auf diesem Server und gehen mit ihm verloren. Trag in der .env unter BACKUP_REPOSITORY einen anderen Server ein und starte „deploy.sh remote-backup“; die Anleitung steht in deploy/origin/README.md.');
        }
        $status = $this->read();
        $success = $this->time($status, 'last_success_at');
        $error = \is_string($status['error'] ?? null) && $status['error'] !== '' ? $status['error'] : null;
        $since = $success ?? $this->time($status, 'enabled_at') ?? $this->directoryTime();
        $hours = $this->settings->int('alerts.backup_overdue_hours');

        if ($since === null || $now->getTimestamp() - $since->getTimestamp() > $hours * 3600) {
            $message = match (true) {
                $success !== null => \sprintf('Die letzte gelungene Sicherung ist vom %s.', $this->format($success)),
                $since !== null => \sprintf('Seit der Einrichtung am %s ist keine Sicherung gelungen.', $this->format($since)),
                default => 'Der Dienst „backup“ hat noch nichts gemeldet.',
            };
            $message .= $error !== null
                ? ' Der letzte Versuch ist gescheitert: '.$error
                : ' Prüfe auf dem Server mit „deploy.sh status“, ob der Dienst „backup“ läuft.';

            return new BackupReport(BackupReport::STATE_ERROR, 'überfällig', $message, $success, $since, $error);
        }
        if ($error !== null) {
            $message = 'Der letzte Versuch ist gescheitert: '.$error.($success !== null ? \sprintf(' Die letzte gelungene Sicherung ist vom %s.', $this->format($success)) : '');

            return new BackupReport(BackupReport::STATE_WARN, 'letzter Versuch gescheitert', $message, $success, $since, $error);
        }
        if ($success === null) {
            $note = \is_string($status['note'] ?? null) && $status['note'] !== '' ? $status['note'] : 'Die erste Sicherung steht noch aus.';

            return new BackupReport(BackupReport::STATE_WARN, 'erste Sicherung steht aus', $note, null, $since);
        }
        $message = \sprintf('Letzte Sicherung am %s', $this->format($success));
        if (\is_int($status['size_bytes'] ?? null)) {
            $message .= ', '.$this->size($status['size_bytes']);
        }
        $checked = $this->time($status, 'checked_at');
        $message .= $checked === null ? '.' : \sprintf('. Zuletzt vom anderen Server zurückgelesen und verglichen am %s.', $this->format($checked));

        return new BackupReport(BackupReport::STATE_OK, 'aktuell', $message, $success, $since);
    }

    /** @return array<string, mixed> leer, wenn die Datei fehlt oder unlesbar ist; dann zählt das Alter des Ordners */
    private function read(): array
    {
        if (!is_file($this->statusFile) || !is_readable($this->statusFile)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->statusFile), true);

        return \is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $status */
    private function time(array $status, string $key): ?\DateTimeImmutable
    {
        $value = $status[$key] ?? null;
        if (!\is_string($value)) {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $value);

        return $time === false ? null : $time;
    }

    private function directoryTime(): ?\DateTimeImmutable
    {
        $directory = \dirname($this->statusFile);
        $time = is_dir($directory) ? filemtime($directory) : false;

        return $time === false ? null : (new \DateTimeImmutable())->setTimestamp($time);
    }

    private function format(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d.m.Y \u\m H:i \U\h\r');
    }

    private function size(int $bytes): string
    {
        $value = (float) max(0, $bytes);
        $unit = 0;
        while ($value >= 1024 && $unit < \count(self::UNITS) - 1) {
            $value /= 1024;
            ++$unit;
        }

        return number_format($value, $unit === 0 ? 0 : 1, ',', '.').' '.self::UNITS[$unit];
    }
}
