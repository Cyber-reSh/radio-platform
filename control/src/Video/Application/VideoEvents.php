<?php

declare(strict_types=1);

namespace App\Video\Application;

use App\Encoder\Domain\SourceEvent;
use App\Shared\Application\ApiException;
use App\Stations\Domain\Station;
use App\Video\Domain\VideoChannel;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Meldungen der Annahme von Video: Bild kommt an, Bild ist weg, die Annahme ist neu gestartet. Sie stehen wie die
 * Meldungen des Encoders im Verlauf des Senders.
 */
final readonly class VideoEvents
{
    /** Die Annahme ist gestartet: Über sie sendet in diesem Augenblick niemand. */
    public const INGEST_STARTED = 'ingest_started';
    public const TYPES = [SourceEvent::VIDEO_CONNECTED, SourceEvent::VIDEO_DISCONNECTED, self::INGEST_STARTED];
    /** Längste Angabe in den Daten einer Meldung. */
    private const VALUE_MAX_LENGTH = 100;

    public function __construct(private EntityManagerInterface $em, private VideoState $state)
    {
    }

    /** @param array<mixed> $data */
    public function handle(?string $stationSlug, string $type, \DateTimeImmutable $at, array $data): void
    {
        if (!\in_array($type, self::TYPES, true)) {
            throw ApiException::invalid(sprintf('Die Meldung „%s“ gehört nicht zur Annahme von Video. Erlaubt sind: %s.', $type, implode(', ', self::TYPES)));
        }
        if ($type === self::INGEST_STARTED) {
            foreach ($this->em->getRepository(VideoChannel::class)->createQueryBuilder('c')->where('c.connectedAt IS NOT NULL')->getQuery()->getResult() as $channel) {
                $channel->disconnected();
                $this->em->persist(new SourceEvent($channel->station(), SourceEvent::VIDEO_DISCONNECTED, $at, ['reason' => self::INGEST_STARTED]));
            }
            $this->em->flush();

            return;
        }
        $station = $stationSlug === null ? null : $this->em->getRepository(Station::class)->findOneBy(['slug' => $stationSlug]);
        if (!$station instanceof Station) {
            throw ApiException::notFound(sprintf('Den Sender „%s“ gibt es nicht. Die Annahme meldet den Pfad, auf dem gesendet wird: live/<kürzel>.', (string) $stationSlug));
        }
        $fields = [];
        foreach ($data as $key => $value) {
            if (\is_string($key) && \is_scalar($value)) {
                $fields[strtolower($key)] = mb_substr((string) $value, 0, self::VALUE_MAX_LENGTH);
            }
        }
        if ($this->state->apply($station, $type, $at, $fields)) {
            $this->em->persist(new SourceEvent($station, $type, $at, $fields));
            $this->em->flush();
        }
    }
}
