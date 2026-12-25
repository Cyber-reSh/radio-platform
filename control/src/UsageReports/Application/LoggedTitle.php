<?php

declare(strict_types=1);

namespace App\UsageReports\Application;

/** Ein Titel im Zeitraum mit allen Angaben, die nachgetragen oder mit irgendeiner Ausstrahlung geliefert wurden. */
final class LoggedTitle
{
    public int $broadcasts = 0;
    public int $playedSeconds = 0;
    public int $firstAt = 0;
    public int $lastAt = 0;

    /**
     * @param array<string, string> $added     nachgetragene Angaben
     * @param array<string, string> $delivered zuerst gelieferte Angaben
     */
    public function __construct(
        public readonly string $rawTitle,
        public readonly array $added,
        public readonly bool $isMusic,
        public array $delivered = [],
    ) {
    }

    /**
     * Nachgetragenes geht vor, danach zählt, was genau diese Ausstrahlung mitbrachte, zuletzt eine andere.
     *
     * @param array<string, string> $own
     *
     * @return array<string, string>
     */
    public function fields(array $own = []): array
    {
        return $this->added + $own + $this->delivered;
    }

    public function count(Broadcast $broadcast): void
    {
        ++$this->broadcasts;
        $this->playedSeconds += $broadcast->playedSeconds;
        $this->firstAt = $this->broadcasts === 1 ? $broadcast->start : min($this->firstAt, $broadcast->start);
        $this->lastAt = max($this->lastAt, $broadcast->start);
    }
}
