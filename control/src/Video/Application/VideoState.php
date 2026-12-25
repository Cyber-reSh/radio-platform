<?php

declare(strict_types=1);

namespace App\Video\Application;

use App\Encoder\Domain\SourceEvent;
use App\Stations\Domain\Station;
use App\Video\Domain\VideoChannel;
use Doctrine\ORM\EntityManagerInterface;

/** Hält am Videokanal fest, ob gerade Bild ankommt. Die Meldungen schickt der Encoder, der die Annahme beobachtet. */
final readonly class VideoState
{
    /** Wege der Zuspielung, die die Annahme kennt. */
    private const PROTOCOLS = ['rtmp', 'srt'];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Übernimmt eine Meldung in den Zustand des Kanals.
     *
     * @param array<string, string> $fields
     *
     * @return bool false, wenn sich nichts ändert: die Meldung kam doppelt oder der Sender hat keinen Videokanal
     */
    public function apply(Station $station, string $type, \DateTimeImmutable $at, array $fields): bool
    {
        $channel = $this->em->getRepository(VideoChannel::class)->findOneBy(['station' => $station]);
        if (!$channel instanceof VideoChannel) {
            return false;
        }
        if ($type === SourceEvent::VIDEO_CONNECTED) {
            if ($channel->connectedAt() !== null) {
                return false;
            }
            $protocol = strtolower($fields['protocol'] ?? '');
            $channel->connected($at, \in_array($protocol, self::PROTOCOLS, true) ? $protocol : null);

            return true;
        }
        if ($channel->connectedAt() === null) {
            return false;
        }
        $channel->disconnected();

        return true;
    }
}
