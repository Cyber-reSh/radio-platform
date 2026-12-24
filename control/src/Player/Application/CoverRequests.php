<?php

declare(strict_types=1);

namespace App\Player\Application;

use App\Encoder\Domain\TrackPlay;
use App\Player\Infrastructure\FindCoverMessage;
use App\Settings\Application\SettingsRegistry;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Gibt bei jedem Titelwechsel die Cover-Suche in Auftrag. Sie läuft im Worker, damit weder die Meldung des Encoders noch
 * die Antwort an einen Player auf die Bilddatenbank wartet.
 */
final readonly class CoverRequests
{
    public function __construct(
        private MessageBusInterface $bus,
        private SettingsRegistry $settings,
        private TitleFilter $titles,
    ) {
    }

    public function titleStarted(TrackPlay $play): void
    {
        $artist = $play->artist();
        $title = $play->title();
        if ($artist === null || $title === null || $this->settings->string('player.cover_source') === 'off' || $this->titles->hides($play->display())) {
            return;
        }
        $this->bus->dispatch(new FindCoverMessage($artist, $title));
    }
}
