<?php

declare(strict_types=1);

namespace App\Stations\Domain;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'station_streams')]
#[ORM\UniqueConstraint(name: 'station_streams_station_template_key', columns: ['station_id', 'template_id'])]
class StationStream
{
    public const DELIVERY_REDIRECT = 'redirect';
    public const DELIVERY_PROXY = 'proxy';
    public const DELIVERY_MODES = [self::DELIVERY_REDIRECT, self::DELIVERY_PROXY];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column]
    private bool $enabled = true;

    #[ORM\Column(length: 10)]
    private string $deliveryMode = self::DELIVERY_REDIRECT;

    /** Shoutcast-kompatibel: Playlist, Pfade und Statusseiten von Shoutcast auf der Hörer-Adresse des Senders. */
    #[ORM\Column(options: ['default' => false])]
    private bool $shoutcast = false;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class, inversedBy: 'streams')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\ManyToOne(targetEntity: StreamTemplate::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private StreamTemplate $template,
    ) {
        $this->id = Uuid::v7();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function template(): StreamTemplate
    {
        return $this->template;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function deliveryMode(): string
    {
        return $this->deliveryMode;
    }

    public function setDeliveryMode(string $mode): void
    {
        $this->deliveryMode = $mode;
    }

    public function isShoutcast(): bool
    {
        return $this->shoutcast;
    }

    public function setShoutcast(bool $shoutcast): void
    {
        $this->shoutcast = $shoutcast;
    }

    public function mount(): string
    {
        return '/'.$this->station->slug().'/'.$this->template->slug();
    }

    /** Reicht der Stream die Quelle unverändert durch? Mit Klangbearbeitung kommt jeder Stream aus dem bearbeiteten Signal. */
    public function isPassthrough(): bool
    {
        return $this->canPassThrough() && !$this->station->isSoundEnabled();
    }

    /**
     * Durchleitung ohne Klangbearbeitung: Die Vorlage erlaubt sie, Vorlage und Quelle sind MP3, und es wurde keine
     * Abweichung erkannt. Nur MP3, weil der Encoder die Ersatzdatei für den durchgereichten Zweig im Format der Quelle
     * erzeugt.
     */
    public function canPassThrough(): bool
    {
        return $this->template->passthroughWhenSourceMatches()
            && $this->template->codec() === 'mp3'
            && $this->station->sourceCodec() === $this->template->codec()
            && !$this->station->sourceFormatMismatch();
    }

    public function effectiveBitrate(): int
    {
        return $this->isPassthrough() ? ($this->station->sourceBitrate() ?? $this->template->bitrate()) : $this->template->bitrate();
    }
}
