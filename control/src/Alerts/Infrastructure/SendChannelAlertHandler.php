<?php

declare(strict_types=1);

namespace App\Alerts\Infrastructure;

use App\Alerts\Application\AlertNotice;
use App\Alerts\Application\ChannelSender;
use App\Alerts\Domain\AlertChannel;
use App\Alerts\Domain\AlertSent;
use App\Settings\Application\SettingsRegistry;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Uid\Uuid;

/**
 * Schickt einen Alarm über einen Kanal und hält das Ergebnis am Kanal fest. Kommt er nicht an, folgen bis zu
 * `alerts.channel_retries` weitere Versuche im Abstand von `alerts.channel_retry_seconds`.
 */
#[AsMessageHandler]
final readonly class SendChannelAlertHandler
{
    /** Entwarnung je Alarm: Ist sie schon raus, käme ein wiederholter Alarm verkehrt herum an. */
    private const ALL_CLEAR = [
        AlertSent::SOURCE_DOWN => AlertSent::SOURCE_BACK,
        AlertSent::SOURCE_SILENT => AlertSent::SOUND_BACK,
        AlertSent::ENCODER_FALLBACK => AlertSent::ENCODER_CURRENT,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private ChannelSender $sender,
        private SettingsRegistry $settings,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SendChannelAlertMessage $message): void
    {
        $channel = $this->em->find(AlertChannel::class, Uuid::fromString($message->channelId));
        if (!$channel instanceof AlertChannel || !$channel->isEnabled() || $this->isOutdated($message, $channel)) {
            return;
        }
        $error = $this->sender->send($channel, new AlertNotice($message->kind, $message->title, $message->message, new \DateTimeImmutable($message->at)));
        $channel->recordResult($error, $this->clock->now());
        $this->em->flush();
        if ($error === null) {
            $this->recordAlert($message, $channel);

            return;
        }
        $last = $message->attempt > $this->settings->int('alerts.channel_retries');
        $this->logger->warning('Alarm „{title}“ kam über den Kanal {type} nicht an (Versuch {attempt}): {reason}{next}', [
            'title' => $message->title, 'type' => $channel->type(), 'attempt' => $message->attempt, 'reason' => $error,
            'next' => $last ? ' Weitere Versuche folgen nicht.' : '',
        ]);
        if (!$last) {
            $this->bus->dispatch($message->retry(), [new DelayStamp($this->settings->int('alerts.channel_retry_seconds') * 1000)]);
        }
    }

    private function isOutdated(SendChannelAlertMessage $message, AlertChannel $channel): bool
    {
        $allClear = self::ALL_CLEAR[$message->kind] ?? null;
        if ($message->attempt === 1 || $allClear === null) {
            return false;
        }

        return (bool) $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM alerts_sent WHERE station_id = ? AND kind = ? AND sent_at >= ? LIMIT 1',
            [$channel->station()->id()->toRfc4122(), $allClear, new \DateTimeImmutable($message->at)],
            [Types::STRING, Types::STRING, Types::DATETIMETZ_IMMUTABLE],
        );
    }

    /** Hält den Alarm mit der ersten Zustellung fest, falls das nicht schon der Versand per E-Mail getan hat. */
    private function recordAlert(SendChannelAlertMessage $message, AlertChannel $channel): void
    {
        $this->em->getConnection()->executeStatement(
            'INSERT INTO alerts_sent (id, station_id, kind, sent_at, recipients) VALUES (?, ?, ?, ?, ?) ON CONFLICT (id) DO NOTHING',
            [$message->alertId, $channel->station()->id()->toRfc4122(), $message->kind, $this->clock->now(), [$channel->type()]],
            [Types::STRING, Types::STRING, Types::STRING, Types::DATETIMETZ_IMMUTABLE, Types::JSON],
        );
    }
}
