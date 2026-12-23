<?php

declare(strict_types=1);

namespace App\Backup\Application;

/**
 * Stand der täglichen Sicherung auf einem anderen Server, in Worten für Leitstand und Mail.
 */
final readonly class BackupReport
{
    public const STATE_OK = 'ok';
    public const STATE_WARN = 'warn';
    public const STATE_ERROR = 'error';

    /** @param \DateTimeImmutable|null $since Zeitpunkt, seit dem keine Sicherung gelungen ist: die letzte gelungene oder die Einrichtung */
    public function __construct(
        public string $state,
        public string $label,
        public string $message,
        public ?\DateTimeImmutable $lastSuccessAt = null,
        public ?\DateTimeImmutable $since = null,
        public ?string $error = null,
    ) {
    }

    public function isOverdue(): bool
    {
        return $this->state === self::STATE_ERROR;
    }
}
