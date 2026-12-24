<?php

declare(strict_types=1);

namespace App\Player\Application;

use App\Delivery\Domain\CustomHost;
use App\Player\Domain\PlayerWidget;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Domain und Streams, die ein Player gerade wirklich nutzt. Gespeichert bleibt die Wahl des Senders; ist sie nicht
 * erreichbar, nennt der Player die Hörer-Adresse und einen eingeschalteten Stream, damit eingebettete Player weiterspielen.
 */
final readonly class PlayerTargets
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Gewählte eigene Domain, solange sie bereit ist; null steht für die Hörer-Adresse des Senders.
     *
     * @param array<string, mixed> $options
     */
    public function host(Station $station, array $options): ?string
    {
        $host = $options['host'] ?? null;
        if (!\is_string($host)) {
            return null;
        }
        $custom = $this->em->getRepository(CustomHost::class)->findOneBy(['station' => $station, 'host' => $host]);

        return $custom instanceof CustomHost && $custom->isReady() ? $host : null;
    }

    /**
     * Eingeschaltete Streams des Players, zuerst der bevorzugte, danach der Ersatz. Ist keiner der gewählten
     * eingeschaltet, springt ein anderer Stream des Senders ein, MP3 zuerst: Das spielt jeder Browser.
     *
     * @param array<string, mixed> $options
     *
     * @return list<StationStream>
     */
    public function streams(Station $station, array $options): array
    {
        $chosen = [];
        foreach ([$options['stream'] ?? null, $options['fallback_stream'] ?? null] as $slug) {
            $stream = \is_string($slug) ? $station->stream($slug) : null;
            if ($stream !== null && $stream->isEnabled() && !\in_array($stream, $chosen, true)) {
                $chosen[] = $stream;
            }
        }
        if ($chosen !== []) {
            return $chosen;
        }
        $running = array_values(array_filter($station->streams(), static fn (StationStream $s): bool => $s->isEnabled()));
        usort($running, static fn (StationStream $a, StationStream $b): int => [$a->template()->codec() !== 'mp3', $a->template()->sort()] <=> [$b->template()->codec() !== 'mp3', $b->template()->sort()]);

        return \array_slice($running, 0, 1);
    }

    /** @return array<string, list<string>> Domain => Namen der eingeschalteten Player, die sie gewählt haben */
    public function namesByHost(Station $station): array
    {
        $names = [];
        foreach ($this->activePlayers($station) as $player) {
            $host = $player->options()['host'] ?? null;
            if (\is_string($host)) {
                $names[$host][] = $player->name();
            }
        }

        return $names;
    }

    /** @return array<string, list<string>> Kürzel des Streams => Namen der eingeschalteten Player, die ihn gerade spielen */
    public function namesByStream(Station $station): array
    {
        $names = [];
        foreach ($this->activePlayers($station) as $player) {
            foreach ($this->streams($station, $player->options()) as $stream) {
                $names[$stream->template()->slug()][] = $player->name();
            }
        }

        return $names;
    }

    /**
     * „A“, „B“ und „C“
     *
     * @param list<string> $names
     */
    public static function quoted(array $names): string
    {
        $quoted = array_map(static fn (string $name): string => '„'.$name.'“', $names);
        $last = array_pop($quoted);

        return $quoted === [] ? (string) $last : implode(', ', $quoted).' und '.$last;
    }

    /** @return list<PlayerWidget> */
    private function activePlayers(Station $station): array
    {
        /** @var list<PlayerWidget> */
        return $this->em->getRepository(PlayerWidget::class)->findBy(['station' => $station, 'enabled' => true], ['name' => 'ASC']);
    }
}
