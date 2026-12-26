<?php

declare(strict_types=1);

namespace App\Video\Application;

use App\Settings\Application\SettingsRegistry;
use App\Video\Domain\VideoChannel;

/**
 * Die Qualitäten eines Videokanals: die des Kanals oder, ohne eigene Angabe, die Einstellung `video.ladder`. Kodierung
 * und Verteiler lesen sie hier, damit beide dieselben Namen verwenden: Aus `720:3000` wird die Qualität `720p`.
 */
final readonly class VideoLadder
{
    /** Einträge der Leiter: Bildhöhe 144 bis 2160 Zeilen, Bitrate des Bildes 100 bis 20000 kbit/s. */
    public const ITEM_PATTERN = '~^(?:14[4-9]|1[5-9]\d|[2-9]\d\d|1\d\d\d|20\d\d|21[0-5]\d|2160):(?:[1-9]\d\d|[1-9]\d\d\d|1\d\d\d\d|20000)$~';
    public const ITEM_HINT = 'Die Leiter kennt Bildhöhen von 144 bis 2160 Zeilen und Bitraten von 100 bis 20000 kbit/s, geschrieben wie 720:3000.';
    /** So viele Qualitäten trägt eine Leiter höchstens; jede kostet Rechenzeit beim Kodieren. */
    public const MAX_VARIANTS = 5;

    public function __construct(private SettingsRegistry $settings)
    {
    }

    /** @return list<string> */
    public function platform(): array
    {
        return $this->settings->list('video.ladder');
    }

    /**
     * Die Qualitäten eines Kanals, die höchste zuerst.
     *
     * @return list<array{variant: string, height: int, kbps: int}>
     */
    public function variants(?VideoChannel $channel): array
    {
        $variants = [];
        foreach ($channel?->ladder() ?? $this->platform() as $entry) {
            [$height, $kbps] = array_map('intval', explode(':', $entry) + [1 => '0']);
            $variants[$height] = ['variant' => $height.'p', 'height' => $height, 'kbps' => $kbps];
        }
        krsort($variants);

        return array_values($variants);
    }

    /**
     * Prüft die Leiter, die ein Sender für seinen Kanal einträgt.
     *
     * @return list<string>|string Die Leiter oder die Meldung, was an ihr nicht stimmt
     */
    public static function check(mixed $ladder): array|string
    {
        if (!\is_array($ladder) || $ladder === [] || !array_is_list($ladder)) {
            return 'Die Leiter ist eine Liste aus ein bis '.self::MAX_VARIANTS.' Qualitäten, etwa 720:3000. Ohne eigene Leiter gilt die der Plattform.';
        }
        if (\count($ladder) > self::MAX_VARIANTS) {
            return sprintf('Die Leiter hat %d Qualitäten, erlaubt sind höchstens %d. Jede Qualität kostet Rechenzeit beim Kodieren.', \count($ladder), self::MAX_VARIANTS);
        }
        $checked = [];
        foreach ($ladder as $entry) {
            if (!\is_string($entry) || preg_match(self::ITEM_PATTERN, $entry) !== 1) {
                return sprintf('„%s“ ist keine Qualität. %s', \is_scalar($entry) ? (string) $entry : 'Der Eintrag', self::ITEM_HINT);
            }
            $height = (int) $entry;
            if (isset($checked[$height])) {
                return sprintf('Die Bildhöhe %d steht zweimal in der Leiter. Jede Höhe kommt einmal vor.', $height);
            }
            $checked[$height] = $entry;
        }

        return array_values($checked);
    }
}
