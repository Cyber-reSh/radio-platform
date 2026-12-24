<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Alerts\Domain\AlertChannel;
use App\Alerts\Infrastructure\SendChannelAlertMessage;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Reiht einen Alarm für alle eingeschalteten Kanäle eines Senders ein. Verschickt wird im Worker, damit ein langsamer
 * Dienst weder den Encoder noch die Live-Abfrage aufhält.
 */
final readonly class AlertChannels
{
    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private CacheItemPoolInterface $cache,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    /** @return list<AlertChannel> in der Reihenfolge, in der sie angelegt wurden */
    public function of(Station $station): array
    {
        /** @var list<AlertChannel> */
        return $this->em->getRepository(AlertChannel::class)->findBy(['station' => $station], ['id' => 'ASC']);
    }

    /**
     * @param bool $recorded ob der Alarm schon festgehalten ist, weil der Versand per E-Mail gelang. Sonst tut es der erste
     *                       Kanal, bei dem er ankommt; bis dahin melden manche Aufrufer denselben Alarm immer wieder.
     */
    public function announce(Station $station, Uuid $alertId, AlertNotice $notice, bool $recorded): void
    {
        $channels = array_filter($this->of($station), static fn (AlertChannel $c): bool => $c->isEnabled());
        if ($channels === [] || (!$recorded && $this->queuedRecently($station, $notice))) {
            return;
        }
        foreach ($channels as $channel) {
            $this->bus->dispatch(new SendChannelAlertMessage(
                $channel->id()->toRfc4122(),
                $alertId->toRfc4122(),
                $notice->kind,
                $notice->title,
                $notice->message,
                $notice->at->format(\DATE_ATOM),
            ));
        }
    }

    private function queuedRecently(Station $station, AlertNotice $notice): bool
    {
        $interval = $this->settings->int('alerts.repeat_interval_seconds');
        $now = $this->clock->now()->getTimestamp();
        $item = $this->cache->getItem('alert_queued_'.sha1($station->id()->toRfc4122().'|'.$notice->kind.'|'.$notice->title));
        // Die Uhr entscheidet; der Zwischenspeicher räumt den Eintrag nur weg.
        if ($item->isHit() && $now < (int) $item->get()) {
            return true;
        }
        $this->cache->save($item->set($now + $interval)->expiresAfter($interval));

        return false;
    }
}
