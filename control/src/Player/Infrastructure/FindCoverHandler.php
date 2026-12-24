<?php

declare(strict_types=1);

namespace App\Player\Infrastructure;

use App\Player\Application\CoverLookup;
use App\Settings\Application\SettingsRegistry;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[AsMessageHandler]
final readonly class FindCoverHandler
{
    public function __construct(private CoverLookup $covers, private SettingsRegistry $settings, private MessageBusInterface $bus)
    {
    }

    public function __invoke(FindCoverMessage $message): void
    {
        $this->covers->find($message->artist, $message->title);
        if (!$this->covers->isPaused($message->artist, $message->title) || $message->attempt >= $this->settings->int('player.cover_attempts')) {
            return;
        }
        $this->bus->dispatch(
            new FindCoverMessage($message->artist, $message->title, $message->attempt + 1),
            [new DelayStamp($this->settings->int('player.cover_retry_seconds') * 1000)],
        );
    }
}
