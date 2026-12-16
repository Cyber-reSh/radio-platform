<?php

declare(strict_types=1);

namespace App\Tests\Sound;

use App\Sound\Application\SoundParameters;
use App\Sound\Domain\StationSound;
use App\Tests\Support\ApiTestCase;

final class StationSoundTest extends ApiTestCase
{
    public function testNewSoundStartsWithInitialPresetOnAirAndAsDraft(): void
    {
        $sound = new StationSound($this->createStation(), new \DateTimeImmutable('2026-12-16 12:00:00'));

        self::assertSame(SoundParameters::presets()[SoundParameters::initialPreset()]['values'], $sound->onAir());
        self::assertSame(SoundParameters::initialPreset(), $sound->draftPreset());
        self::assertFalse($sound->hasPendingDraft());
    }

    public function testDraftApplyAndDiscardSurviveTheDatabase(): void
    {
        $station = $this->createStation();
        $sound = new StationSound($station, new \DateTimeImmutable('2026-12-16 12:00:00'));
        $this->em()->persist($sound);
        $sound->setDraft([...$sound->draft(), 'input_gain' => 2.5], new \DateTimeImmutable('2026-12-16 12:01:00'));
        $this->em()->flush();
        $this->em()->clear();

        $sound = $this->em()->getRepository(StationSound::class)->findOneBy(['station' => $station->id()]);
        self::assertInstanceOf(StationSound::class, $sound);
        self::assertSame(2.5, $sound->draft()['input_gain']);
        self::assertSame(SoundParameters::PRESET_CUSTOM, $sound->draftPreset());
        self::assertTrue($sound->hasPendingDraft());

        $sound->apply('Erika Muster', new \DateTimeImmutable('2026-12-16 12:02:00'));
        self::assertSame(2.5, $sound->onAir()['input_gain']);
        self::assertSame('Erika Muster', $sound->appliedBy());
        self::assertFalse($sound->hasPendingDraft());

        $sound->setDraft(SoundParameters::presets()['strong']['values'], new \DateTimeImmutable('2026-12-16 12:03:00'));
        self::assertSame('strong', $sound->draftPreset());
        $sound->discard(new \DateTimeImmutable('2026-12-16 12:04:00'));
        self::assertSame(2.5, $sound->draft()['input_gain']);
        self::assertSame(SoundParameters::PRESET_CUSTOM, $sound->draftPreset());
    }
}
