<?php

declare(strict_types=1);

namespace App\Sound\Application;

use App\Stations\Domain\Station;

/**
 * Weg zum encoder-agent für Klangwerte, Messwerte und Vorhören. Fehler kommen als SoundAgentException mit deutscher
 * Meldung.
 */
interface SoundAgent
{
    /** @param array<string, mixed> $payload Werte wie in SoundPayload::forStation() */
    public function apply(Station $station, array $payload): void;

    /** @return array<string, mixed> Messwerte, wie Liquidsoap sie liefert */
    public function meters(Station $station): array;

    /** @return array<string, mixed> Zustand des Vorhörens */
    public function preview(Station $station, string $action): array;

    /**
     * Vorhör-Audio in Stücken, höchstens $maxSeconds lang.
     *
     * @return iterable<string>
     */
    public function previewStream(Station $station, int $maxSeconds): iterable;
}
