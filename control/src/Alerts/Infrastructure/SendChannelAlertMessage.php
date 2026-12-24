<?php

declare(strict_types=1);

namespace App\Alerts\Infrastructure;

/**
 * Auftrag, einen Alarm über einen Kanal zu schicken. Er nennt nur den Kanal, dessen Zugangsdaten liest erst der Worker.
 */
final readonly class SendChannelAlertMessage
{
    public function __construct(
        public string $channelId,
        public string $alertId,
        public string $kind,
        public string $title,
        public string $message,
        public string $at,
        public int $attempt = 1,
    ) {
    }

    public function retry(): self
    {
        return new self($this->channelId, $this->alertId, $this->kind, $this->title, $this->message, $this->at, $this->attempt + 1);
    }
}
