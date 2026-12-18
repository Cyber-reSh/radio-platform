<?php

declare(strict_types=1);

namespace App\Sound\Application;

/**
 * Alle Regler der Klangbearbeitung mit Grenzen, Vorgaben und Voreinstellungen an einer Stelle. Daraus entstehen die
 * Prüfung der Schnittstelle, die Werte im Liquidsoap-Skript und die Regler der Oberfläche.
 */
final class SoundParameters
{
    public const PRESET_CUSTOM = 'custom';

    /** Anzahl der Bänder des Mehrband-Kompressors. Liquidsoap braucht sie beim Start, sie ist deshalb Teil des Skripts. */
    public const BANDS = 4;

    /** Name des Vorhör-Mounts im Encoder; control und Skript nutzen ihn beide. */
    public const PREVIEW_MOUNT = 'preview';

    /** @var array<string, SoundParameter>|null */
    private static ?array $all = null;

    /** @return array<string, array{label: string, description: string}> */
    public static function stages(): array
    {
        return [
            'input' => ['label' => 'Eingang', 'description' => 'Hebt oder senkt das Signal der Zuspielung, bevor die Bearbeitung beginnt.'],
            'highpass' => ['label' => 'Trittschallfilter', 'description' => 'Entfernt tiefes Rumpeln, das niemand hört, das aber Lautheit und Begrenzer belastet.'],
            'agc' => ['label' => 'Regelverstärker', 'description' => 'Gleicht leise und laute Beiträge langsam auf eine gemeinsame Lautheit an.'],
            'eq' => ['label' => 'Equalizer', 'description' => 'Hebt oder senkt Bass, Präsenz und Höhen.'],
            'multiband' => ['label' => 'Mehrband-Kompressor', 'description' => 'Verdichtet vier Frequenzbereiche getrennt. Das macht den Klang dichter und gleichmäßiger.'],
            'stereo' => ['label' => 'Stereobreite', 'description' => 'Macht das Stereobild breiter oder schmaler.'],
            'limiter' => ['label' => 'Begrenzer', 'description' => 'Hält Spitzen unter der Obergrenze, damit nichts übersteuert. Ein Clipper fängt den Rest ab.'],
        ];
    }

    /** @return array<string, SoundParameter> */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        $list = [
            self::float('input_gain', 'input', 'Pegel', 0.0, 'Verstärkung des Eingangs.', -12, 12, 0.5, 'dB', neutral: 0.0),

            self::bool('highpass_enabled', 'highpass', 'Trittschallfilter an', true),
            self::float('highpass_frequency', 'highpass', 'Grenzfrequenz', 40.0, 'Darunter wird das Signal abgesenkt.', 20, 200, 1, 'Hz', neutral: 5.0),

            self::bool('agc_enabled', 'agc', 'Regelverstärker an', true),
            self::float('agc_target', 'agc', 'Ziel-Lautheit', -16.0, 'Auf diese Lautheit regelt der Verstärker. Für Streams sind −16 bis −14 LUFS üblich.', -24, -8, 0.5, 'LUFS'),
            self::float('agc_up', 'agc', 'Tempo nach oben', 10.0, 'So langsam hebt der Verstärker leise Stellen an.', 1, 60, 0.5, 's', true),
            self::float('agc_down', 'agc', 'Tempo nach unten', 1.0, 'So schnell senkt der Verstärker laute Stellen ab.', 0.1, 10, 0.1, 's', true),
            self::float('agc_threshold', 'agc', 'Schwelle', -40.0, 'Leiser als diese Schwelle hebt der Verstärker nichts an, damit Pausen still bleiben.', -70, -20, 1, 'dB', true),

            self::bool('eq_enabled', 'eq', 'Equalizer an', false),
            self::float('eq_bass_gain', 'eq', 'Bass', 0.0, 'Anhebung oder Absenkung im Bass.', -12, 12, 0.5, 'dB', neutral: 0.0),
            self::float('eq_bass_frequency', 'eq', 'Bass bei', 80.0, 'Mittenfrequenz des Bassbands.', 40, 250, 5, 'Hz'),
            self::float('eq_bass_q', 'eq', 'Bass Güte', 0.7, 'Breite des Bassbands; kleinere Werte wirken breiter.', 0.3, 4, 0.1, '', true),
            self::float('eq_presence_gain', 'eq', 'Präsenz', 0.0, 'Anhebung oder Absenkung im Bereich der Stimme.', -12, 12, 0.5, 'dB', neutral: 0.0),
            self::float('eq_presence_frequency', 'eq', 'Präsenz bei', 3000.0, 'Mittenfrequenz des Präsenzbands.', 1000, 6000, 100, 'Hz'),
            self::float('eq_presence_q', 'eq', 'Präsenz Güte', 1.0, 'Breite des Präsenzbands.', 0.3, 4, 0.1, '', true),
            self::float('eq_treble_gain', 'eq', 'Höhen', 0.0, 'Anhebung oder Absenkung in den Höhen.', -12, 12, 0.5, 'dB', neutral: 0.0),
            self::float('eq_treble_frequency', 'eq', 'Höhen bei', 10000.0, 'Mittenfrequenz des Höhenbands.', 6000, 16000, 250, 'Hz'),
            self::float('eq_treble_q', 'eq', 'Höhen Güte', 0.7, 'Breite des Höhenbands.', 0.3, 4, 0.1, '', true),

            self::bool('multiband_enabled', 'multiband', 'Mehrband-Kompressor an', true),
            self::float('multiband_split_1', 'multiband', 'Übergang Bass/Tiefmitten', 150.0, 'Grenze zwischen Band 1 und Band 2.', 60, 400, 5, 'Hz', true),
            self::float('multiband_split_2', 'multiband', 'Übergang Tiefmitten/Hochmitten', 800.0, 'Grenze zwischen Band 2 und Band 3.', 400, 2500, 50, 'Hz', true),
            self::float('multiband_split_3', 'multiband', 'Übergang Hochmitten/Höhen', 4000.0, 'Grenze zwischen Band 3 und Band 4.', 2500, 8000, 100, 'Hz', true),
        ];
        $bandNames = [1 => 'Bass', 2 => 'Tiefmitten', 3 => 'Hochmitten', 4 => 'Höhen'];
        $bandDefaults = [
            1 => ['threshold' => -20.0, 'ratio' => 2.5, 'attack' => 30.0, 'release' => 300.0],
            2 => ['threshold' => -20.0, 'ratio' => 2.0, 'attack' => 20.0, 'release' => 200.0],
            3 => ['threshold' => -20.0, 'ratio' => 2.0, 'attack' => 10.0, 'release' => 150.0],
            4 => ['threshold' => -22.0, 'ratio' => 2.5, 'attack' => 5.0, 'release' => 100.0],
        ];
        foreach ($bandNames as $band => $name) {
            $d = $bandDefaults[$band];
            $list[] = self::float("multiband_b{$band}_threshold", 'multiband', "$name: Schwelle", $d['threshold'], 'Ab diesem Pegel verdichtet das Band.', -40, 0, 0.5, 'dB');
            $list[] = self::float("multiband_b{$band}_ratio", 'multiband', "$name: Verhältnis", $d['ratio'], 'So stark verdichtet das Band über der Schwelle; 1 heißt gar nicht.', 1, 10, 0.1, ':1');
            $list[] = self::float("multiband_b{$band}_gain", 'multiband', "$name: Pegel", 0.0, 'Pegel des Bands nach der Verdichtung.', -12, 12, 0.5, 'dB');
            $list[] = self::float("multiband_b{$band}_attack", 'multiband', "$name: Ansprechzeit", $d['attack'], 'So schnell greift die Verdichtung.', 0.5, 200, 0.5, 'ms', true);
            $list[] = self::float("multiband_b{$band}_release", 'multiband', "$name: Rücklaufzeit", $d['release'], 'So schnell lässt die Verdichtung wieder los.', 10, 2000, 10, 'ms', true);
        }
        $list = [...$list,
            self::bool('stereo_enabled', 'stereo', 'Stereobreite an', false),
            self::float('stereo_width', 'stereo', 'Breite', 0.2, '−1 ist Mono, 0 unverändert, positive Werte breiter.', -1, 1, 0.05, '', neutral: 0.0),

            self::bool('limiter_enabled', 'limiter', 'Begrenzer an', true),
            self::float('limiter_ceiling', 'limiter', 'Obergrenze', -1.5, 'Höher geht kein Pegel. Mit −1 dB oder weniger bleibt Luft für MP3 und AAC.', -6, -0.1, 0.1, 'dB', neutral: 0.0),
            self::float('limiter_release', 'limiter', 'Rücklaufzeit', 50.0, 'So schnell lässt der Begrenzer wieder los.', 10, 1000, 5, 'ms', true),
            self::float('limiter_attack', 'limiter', 'Ansprechzeit', 1.0, 'So schnell greift der Begrenzer.', 0.1, 20, 0.1, 'ms', true),
            self::float('limiter_ratio', 'limiter', 'Verhältnis', 20.0, 'Ab 10:1 arbeitet der Kompressor als Begrenzer.', 4, 50, 1, ':1', true),
        ];

        $all = [];
        foreach ($list as $parameter) {
            $all[$parameter->key] = $parameter;
        }

        return self::$all = $all;
    }

    /** @return array<string, float|bool> */
    public static function defaults(): array
    {
        return array_map(static fn (SoundParameter $p) => $p->default, self::all());
    }

    /**
     * Voreinstellungen: Name, Texte und die vollständigen Werte.
     *
     * @return array<string, array{label: string, description: string, values: array<string, float|bool>}>
     */
    public static function presets(): array
    {
        $bands = static function (float $threshold, array $ratios, array $gains = [0.0, 0.0, 0.0, 0.0]): array {
            $values = [];
            foreach ([1, 2, 3, 4] as $i => $band) {
                $values["multiband_b{$band}_threshold"] = $threshold;
                $values["multiband_b{$band}_ratio"] = $ratios[$i];
                $values["multiband_b{$band}_gain"] = $gains[$i];
            }

            return $values;
        };
        $presets = [
            'limiter_only' => ['Nur Begrenzer', 'Für Signale, die schon fertig bearbeitet ankommen, etwa ein UKW-Zuspiel. Nur Spitzen werden abgefangen.', [
                'highpass_enabled' => false, 'agc_enabled' => false, 'eq_enabled' => false, 'multiband_enabled' => false,
                'stereo_enabled' => false, 'limiter_enabled' => true, 'limiter_ceiling' => -1.0,
            ]],
            'gentle' => ['Sanft', 'Gleicht Lautheit behutsam an und verdichtet wenig. Gut für Wort und Klassik.', [
                'agc_target' => -16.0, 'agc_up' => 15.0, 'agc_down' => 3.0,
                ...$bands(-18.0, [1.5, 1.5, 1.5, 1.5]),
            ]],
            'radio' => ['Radio', 'Ausgewogene Lautheit mit dichterem Klang. Gut für die meisten Musikprogramme.', [
                'agc_target' => -15.0,
                ...$bands(-22.0, [2.5, 2.0, 2.0, 2.5]),
            ]],
            'strong' => ['Kräftig', 'Laut und dicht, mit etwas mehr Bass und Breite. Gut für Pop und Dance.', [
                'agc_target' => -13.0, 'agc_up' => 6.0, 'agc_down' => 1.0,
                ...$bands(-26.0, [3.5, 3.0, 3.0, 3.5], [1.5, 0.0, 0.0, 1.0]),
                'stereo_enabled' => true, 'stereo_width' => 0.15, 'limiter_ceiling' => -1.0,
            ]],
        ];

        $result = [];
        foreach ($presets as $name => [$label, $description, $overrides]) {
            $result[$name] = ['label' => $label, 'description' => $description, 'values' => array_replace(self::defaults(), $overrides)];
        }

        return $result;
    }

    /** Vorgabe für einen Sender, der noch keinen Klang gespeichert hat. */
    public static function initialPreset(): string
    {
        return 'radio';
    }

    /**
     * Gespeicherte Werte vervollständigen: fehlende Regler bekommen ihre Vorgabe, unbekannte fallen weg, Werte außerhalb
     * der heutigen Grenzen werden auf die Grenze gesetzt.
     *
     * @param array<array-key, mixed> $stored
     *
     * @return array<string, float|bool>
     */
    public static function complete(array $stored): array
    {
        $values = [];
        foreach (self::all() as $key => $parameter) {
            $value = $stored[$key] ?? null;
            if ($parameter->isBool()) {
                $values[$key] = \is_bool($value) ? $value : (bool) $parameter->default;
                continue;
            }
            $values[$key] = \is_int($value) || \is_float($value)
                ? max($parameter->min, min($parameter->max, (float) $value))
                : (float) $parameter->default;
        }

        return $values;
    }

    /**
     * Prüft Eingaben. Nur die übergebenen Schlüssel werden geprüft; die Reihenfolge der Übergänge im Mehrband-Kompressor
     * wird mit den übrigen Werten aus $current geprüft.
     *
     * @param array<array-key, mixed>   $input
     * @param array<string, float|bool> $current
     *
     * @return array<string, string> Meldung je Schlüssel, leer bei gültigen Werten
     */
    public static function validate(array $input, array $current): array
    {
        $all = self::all();
        $errors = [];
        foreach ($input as $key => $value) {
            $key = (string) $key;
            $parameter = $all[$key] ?? null;
            if ($parameter === null) {
                $errors[$key] = sprintf('Den Regler „%s“ gibt es nicht. Lade die Seite neu, damit die Oberfläche die aktuellen Regler kennt.', $key);
                continue;
            }
            if ($parameter->isBool()) {
                if (!\is_bool($value)) {
                    $errors[$key] = sprintf('„%s“ muss an oder aus sein (true oder false).', $parameter->label);
                }
                continue;
            }
            if (!\is_int($value) && !\is_float($value) || !is_finite((float) $value)) {
                $errors[$key] = sprintf('„%s“ muss eine Zahl sein.', $parameter->label);
                continue;
            }
            if ((float) $value < $parameter->min || (float) $value > $parameter->max) {
                $errors[$key] = sprintf('„%s“ muss zwischen %s und %s%s liegen.', $parameter->label, self::number($parameter->min), self::number($parameter->max), $parameter->unit !== '' && $parameter->unit !== ':1' ? ' '.$parameter->unit : '');
            }
        }

        $merged = array_replace($current, array_diff_key($input, $errors));
        $splits = [(float) ($merged['multiband_split_1'] ?? 0), (float) ($merged['multiband_split_2'] ?? 0), (float) ($merged['multiband_split_3'] ?? 0)];
        if (!($splits[0] < $splits[1] && $splits[1] < $splits[2])) {
            $errors['multiband_split_2'] = sprintf(
                'Die Übergänge des Mehrband-Kompressors müssen von unten nach oben steigen, eingetragen sind %s Hz, %s Hz und %s Hz. Ändere einen Übergang so, dass jeder höher liegt als der vorige.',
                self::number($splits[0]), self::number($splits[1]), self::number($splits[2]),
            );
        }

        return $errors;
    }

    /**
     * Werte für Liquidsoap: Schalter werden 1 oder 0, Regler einer ausgeschalteten Stufe bekommen ihren neutralen Wert.
     *
     * @param array<string, float|bool> $values vollständige Werte, siehe complete()
     *
     * @return array<string, float>
     */
    public static function effective(array $values): array
    {
        $effective = [];
        foreach (self::all() as $key => $parameter) {
            if ($parameter->isBool()) {
                $effective[$key] = ($values[$key] ?? $parameter->default) === true ? 1.0 : 0.0;
                continue;
            }
            $stageOn = ($values[$parameter->stage.'_enabled'] ?? true) === true;
            $effective[$key] = !$stageOn && $parameter->neutral !== null ? $parameter->neutral : (float) ($values[$key] ?? $parameter->default);
        }

        return $effective;
    }

    /**
     * Grenzen der Werte für Liquidsoap, einschließlich der neutralen Werte. Liquidsoap lehnt alles außerhalb ab.
     *
     * @return array<string, array{0: float, 1: float}>
     */
    public static function bounds(): array
    {
        $bounds = [];
        foreach (self::all() as $key => $parameter) {
            $bounds[$key] = $parameter->isBool()
                ? [0.0, 1.0]
                : [min($parameter->min, $parameter->neutral ?? $parameter->min), max($parameter->max, $parameter->neutral ?? $parameter->max)];
        }

        return $bounds;
    }

    /**
     * Name der Voreinstellung, der die Werte genau entsprechen, sonst „custom“.
     *
     * @param array<string, float|bool> $values
     */
    public static function matchingPreset(array $values): string
    {
        foreach (self::presets() as $name => $preset) {
            if (self::complete($values) == $preset['values']) {
                return $name;
            }
        }

        return self::PRESET_CUSTOM;
    }

    /** @return array<string, mixed> Beschreibung für die Oberfläche */
    public static function describe(): array
    {
        $stages = [];
        foreach (self::stages() as $key => $stage) {
            $stages[] = ['key' => $key, ...$stage];
        }
        $presets = [];
        foreach (self::presets() as $key => $preset) {
            $presets[] = ['key' => $key, 'label' => $preset['label'], 'description' => $preset['description'], 'values' => $preset['values']];
        }

        return [
            'stages' => $stages,
            'parameters' => array_values(array_map(static fn (SoundParameter $p) => $p->toArray(), self::all())),
            'presets' => $presets,
        ];
    }

    private static function number(float $value): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.'));
    }

    private static function float(string $key, string $stage, string $label, float $default, string $description, float $min, float $max, float $step, string $unit, bool $advanced = false, ?float $neutral = null): SoundParameter
    {
        return new SoundParameter($key, $stage, $label, SoundParameter::TYPE_FLOAT, $default, $description, $min, $max, $step, $unit, $advanced, $neutral);
    }

    private static function bool(string $key, string $stage, string $label, bool $default): SoundParameter
    {
        return new SoundParameter($key, $stage, $label, SoundParameter::TYPE_BOOL, $default, sprintf('Schaltet die Stufe „%s“ ein oder aus.', self::stages()[$stage]['label']));
    }
}
