<?php

declare(strict_types=1);

namespace App\Tests\Sound;

use App\Sound\Application\SoundParameters;
use PHPUnit\Framework\TestCase;

final class SoundParametersTest extends TestCase
{
    public function testEveryDefaultLiesWithinItsBounds(): void
    {
        foreach (SoundParameters::all() as $key => $parameter) {
            self::assertArrayHasKey($parameter->stage, SoundParameters::stages(), $key);
            if ($parameter->isBool()) {
                self::assertIsBool($parameter->default, $key);
                continue;
            }
            self::assertGreaterThanOrEqual($parameter->min, $parameter->default, $key);
            self::assertLessThanOrEqual($parameter->max, $parameter->default, $key);
            self::assertGreaterThan(0, $parameter->step, $key);
        }
        self::assertSame([], SoundParameters::validate(SoundParameters::defaults(), SoundParameters::defaults()));
    }

    public function testEveryPresetIsValidAndComplete(): void
    {
        self::assertArrayHasKey(SoundParameters::initialPreset(), SoundParameters::presets());
        foreach (SoundParameters::presets() as $name => $preset) {
            self::assertSame(array_keys(SoundParameters::all()), array_keys($preset['values']), $name);
            self::assertSame([], SoundParameters::validate($preset['values'], $preset['values']), $name);
            self::assertSame($name, SoundParameters::matchingPreset($preset['values']));
        }
    }

    public function testOutOfRangeValueIsRejectedWithLabelBoundsAndUnit(): void
    {
        $errors = SoundParameters::validate(['limiter_ceiling' => 0.5, 'agc_target' => -30], SoundParameters::defaults());

        self::assertSame('„Obergrenze“ muss zwischen -6 und -0,1 dB liegen.', $errors['limiter_ceiling']);
        self::assertSame('„Ziel-Lautheit“ muss zwischen -24 und -8 LUFS liegen.', $errors['agc_target']);
    }

    public function testUnknownKeysAndWrongTypesAreRejected(): void
    {
        $errors = SoundParameters::validate(['bogus' => 1, 'eq_enabled' => 1, 'input_gain' => '3'], SoundParameters::defaults());

        self::assertStringContainsString('Den Regler „bogus“ gibt es nicht', $errors['bogus']);
        self::assertSame('„Equalizer an“ muss an oder aus sein (true oder false).', $errors['eq_enabled']);
        self::assertSame('„Pegel“ muss eine Zahl sein.', $errors['input_gain']);
    }

    public function testCrossoverFrequenciesMustRise(): void
    {
        $errors = SoundParameters::validate(['multiband_split_2' => 2000.0, 'multiband_split_3' => 2500.0], SoundParameters::defaults());
        self::assertSame([], $errors);

        $errors = SoundParameters::validate(['multiband_split_1' => 400.0, 'multiband_split_2' => 400.0], SoundParameters::defaults());
        self::assertStringContainsString('400 Hz, 400 Hz und 4000 Hz', $errors['multiband_split_2']);
    }

    public function testCompleteFillsMissingDropsUnknownAndClampsStoredValues(): void
    {
        $values = SoundParameters::complete(['agc_target' => -40, 'input_gain' => 3, 'eq_enabled' => 'ja', 'old_key' => 1.0]);

        self::assertSame(array_keys(SoundParameters::all()), array_keys($values));
        self::assertSame(-24.0, $values['agc_target']);
        self::assertSame(3.0, $values['input_gain']);
        self::assertFalse($values['eq_enabled']);
        self::assertSame(40.0, $values['highpass_frequency']);
    }

    public function testDisabledStageGetsNeutralValues(): void
    {
        $values = SoundParameters::complete([
            'eq_enabled' => false, 'eq_bass_gain' => 6.0, 'eq_bass_frequency' => 100.0,
            'limiter_enabled' => false, 'limiter_ceiling' => -3.0,
            'stereo_enabled' => true, 'stereo_width' => 0.4,
            'highpass_enabled' => false,
        ]);
        $effective = SoundParameters::effective($values);

        self::assertSame(0.0, $effective['eq_enabled']);
        self::assertSame(0.0, $effective['eq_bass_gain']);
        self::assertSame(100.0, $effective['eq_bass_frequency']);
        self::assertSame(0.0, $effective['limiter_ceiling']);
        self::assertSame(1.0, $effective['stereo_enabled']);
        self::assertSame(0.4, $effective['stereo_width']);
        self::assertSame(5.0, $effective['highpass_frequency']);
        foreach ($effective as $key => $value) {
            [$min, $max] = SoundParameters::bounds()[$key];
            self::assertTrue($value >= $min && $value <= $max, $key);
        }
    }

    public function testChangedValueNoLongerMatchesAPreset(): void
    {
        $values = SoundParameters::presets()['gentle']['values'];
        $values['input_gain'] = 1.5;

        self::assertSame(SoundParameters::PRESET_CUSTOM, SoundParameters::matchingPreset($values));
    }
}
