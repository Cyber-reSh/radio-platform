<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Alerts\Domain\AlertSent;

/**
 * Kurze Fassung eines Alarms für Handy und Webhook.
 */
final readonly class AlertNotice
{
    /** Testalarm aus der Oberfläche; er zählt nicht als Alarm. */
    public const TEST = 'test';

    /** Zustände, in denen gerade kein Programm vom Studio kommt. */
    private const ALARMS = [AlertSent::SOURCE_DOWN, AlertSent::SOURCE_SILENT, self::TEST];
    private const ALL_CLEAR = [AlertSent::SOURCE_BACK, AlertSent::SOUND_BACK, AlertSent::ENCODER_CURRENT];

    public function __construct(
        public string $kind,
        public string $title,
        public string $message,
        public \DateTimeImmutable $at,
    ) {
    }

    public function isAlarm(): bool
    {
        return \in_array($this->kind, self::ALARMS, true);
    }

    public function isAllClear(): bool
    {
        return \in_array($this->kind, self::ALL_CLEAR, true);
    }
}
