<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use App\Recordings\Domain\RecordedFile;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;

/**
 * Sucht für einen Zeitraum die Stellen in den Dateien. Der Browser holt die Teile einzeln vom Webserver und setzt sie
 * zusammen; weil jeder Teil auf einer Rahmengrenze beginnt, entsteht eine abspielbare Datei ohne neues Kodieren.
 */
final readonly class RecordingExcerpts
{
    public function __construct(private RecordingStore $store, private SettingsRegistry $settings)
    {
    }

    /**
     * @return array{codec: string, bytes: int, parts: list<array{name: string, from: int, to: int}>, gaps: list<array{int, int}>}
     *                                                                                                                            Ende eines Teils ausgeschlossen, Lücken in Millisekunden
     */
    public function find(string $stationId, int $fromMs, int $toMs): array
    {
        if ($toMs <= $fromMs) {
            throw ApiException::invalid('Das Ende des Ausschnitts muss nach dem Beginn liegen. Prüfe die beiden Uhrzeiten.', ['to' => 'Muss nach dem Beginn liegen.']);
        }
        $maxMinutes = $this->settings->int('recording.excerpt_max_minutes');
        if ($toMs - $fromMs > $maxMinutes * 60000) {
            throw ApiException::invalid(\sprintf('Ein Ausschnitt ist höchstens %d Minuten lang (Einstellung „Längster Ausschnitt“). Wähle einen kürzeren Zeitraum oder lade ganze Dateien herunter.', $maxMinutes), ['to' => 'Zeitraum zu lang.']);
        }
        $files = $this->store->files($stationId, $fromMs, $toMs);
        if ($files === []) {
            throw ApiException::invalid('Aus diesem Zeitraum gibt es keinen Mitschnitt. Wähle eine Zeit, die in der Liste des Tages steht.', ['from' => 'Kein Mitschnitt.']);
        }
        $codec = $files[0]->codec;
        $parts = [];
        $gaps = [];
        $bytes = 0;
        $cursor = $fromMs;
        foreach ($files as $file) {
            if ($file->codec !== $codec) {
                $time = RecordingTime::local($file->startMs)->format('H:i:s');
                throw ApiException::invalid(\sprintf('Um %s Uhr wechselt der Mitschnitt das Format, beide Teile passen nicht in eine Datei. Lade einen Ausschnitt bis %s Uhr und einen ab %s Uhr herunter.', $time, $time, $time), ['to' => \sprintf('Höchstens bis %s Uhr.', $time)]);
            }
            $gaps = [...$gaps, ...$this->gap($cursor, $file->startMs)];
            [$from, $to] = $file->byteRange(max($cursor, $file->startMs), $toMs);
            if ($to > $from) {
                $parts[] = ['name' => $file->name, 'from' => $from, 'to' => $to];
                $bytes += $to - $from;
            }
            $cursor = max($cursor, $file->endMs());
        }

        return ['codec' => $codec, 'bytes' => $bytes, 'parts' => $parts, 'gaps' => [...$gaps, ...$this->gap($cursor, $toMs)]];
    }

    /**
     * Lücken zwischen aufeinanderfolgenden Dateien.
     *
     * @param list<RecordedFile> $files
     *
     * @return list<array{int, int}>
     */
    public function gaps(array $files): array
    {
        $gaps = [];
        foreach ($files as $i => $file) {
            if ($i > 0) {
                $gaps = [...$gaps, ...$this->gap($files[$i - 1]->endMs(), $file->startMs)];
            }
        }

        return $gaps;
    }

    /** @return list<array{int, int}> */
    private function gap(int $fromMs, int $toMs): array
    {
        return $toMs - $fromMs >= $this->settings->int('recording.gap_seconds') * 1000 ? [[$fromMs, $toMs]] : [];
    }
}
