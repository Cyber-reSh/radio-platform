<?php

declare(strict_types=1);

namespace App\Tests\Settings;

use App\Settings\Application\SettingsRegistry;
use App\Settings\Application\SettingValidationError;
use App\Shared\Domain\AuditEvent;
use App\Tests\Support\ApiTestCase;

final class SettingsRegistryTest extends ApiTestCase
{
    private SettingsRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->service(SettingsRegistry::class);
    }

    public function testDefaultIsReturnedWithoutStoredValue(): void
    {
        self::assertSame(60, $this->registry->get('alerts.source_down_after_seconds'));
    }

    public function testStoredValueOverridesDefault(): void
    {
        $this->registry->set('alerts.source_down_after_seconds', 120, $this->createUser());
        self::assertSame(120, $this->registry->get('alerts.source_down_after_seconds'));
    }

    public function testNumericStringIsAccepted(): void
    {
        $this->registry->set('live.poll_interval_seconds', '30', null);
        self::assertSame(30, $this->registry->get('live.poll_interval_seconds'));
    }

    public function testValueOutsideBoundsIsRejectedWithGermanMessage(): void
    {
        $this->expectException(SettingValidationError::class);
        $this->expectExceptionMessage('Der Wert für „Alarm nach Ausfall“ muss zwischen 10 und 3600 Sekunden liegen.');
        $this->registry->set('alerts.source_down_after_seconds', 5, null);
    }

    public function testUnknownKeyIsRejected(): void
    {
        $this->expectExceptionMessage('Die Einstellung „alerts.nope“ gibt es nicht.');
        $this->registry->get('alerts.nope');
    }

    public function testListItemsAreValidated(): void
    {
        $this->expectExceptionMessage('Der Eintrag „Web Player“ in „Verbreitungswege“ passt nicht.');
        $this->registry->set('distribution.channels', ['web=Web', 'Web Player'], null);
    }

    public function testAllowedValuesAreEnforced(): void
    {
        $this->expectExceptionMessage('Für „Zeichensatz der Titel von Shoutcast-Sendeprogrammen“ sind nur diese Werte erlaubt');
        $this->registry->set('encoder.icy_metadata_charset', 'KOI8-R', null);
    }

    public function testAllowedNumbersAreEnforced(): void
    {
        $this->registry->set('sound.preview_bitrate', '128', null);
        self::assertSame(128, $this->registry->get('sound.preview_bitrate'));
        $this->expectExceptionMessage('Für „Bitrate des Vorhör-Streams“ sind nur diese Werte erlaubt: 64, 80, 96, 112, 128, 160, 192, 224, 256, 320 kbps.');
        $this->registry->set('sound.preview_bitrate', 100, null);
    }

    public function testChangeIsAudited(): void
    {
        $user = $this->createUser();
        $this->registry->set('status.played_history_size', 3, $user);
        $event = $this->em()->getRepository(AuditEvent::class)->findOneBy(['action' => 'setting.changed']);
        self::assertNotNull($event);
        self::assertSame(['old' => 10, 'new' => 3], $event->data());
        self::assertTrue($event->actorId()?->equals($user->id()));
    }

    public function testRestoreDefault(): void
    {
        $this->registry->set('status.played_history_size', 3, null);
        $this->registry->restoreDefault('status.played_history_size', null);
        self::assertSame(10, $this->registry->get('status.played_history_size'));
    }
}
