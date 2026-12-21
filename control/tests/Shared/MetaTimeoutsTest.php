<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Settings\Application\SettingsRegistry;
use App\Settings\Application\SettingValidationError;
use App\Tests\Support\ApiTestCase;

/** Die Wartezeiten der Oberfläche kommen aus den Einstellungen (Issue 14). */
final class MetaTimeoutsTest extends ApiTestCase
{
    public function testMetaCarriesTheTimeoutsWithDefaultsAndChanges(): void
    {
        $meta = $this->json('GET', '/api/meta');
        self::assertSame(20, $meta['request_timeout_seconds']);
        self::assertSame(300, $meta['upload_timeout_seconds']);

        $settings = $this->service(SettingsRegistry::class);
        $settings->set('ui.request_timeout_seconds', 45, null);
        $settings->set('ui.upload_timeout_seconds', 900, null);
        $meta = $this->json('GET', '/api/meta');
        self::assertSame(45, $meta['request_timeout_seconds']);
        self::assertSame(900, $meta['upload_timeout_seconds']);
    }

    public function testTimeoutsHaveLimitsWithAGermanMessage(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        foreach ([['ui.request_timeout_seconds', 2], ['ui.request_timeout_seconds', 301], ['ui.upload_timeout_seconds', 10]] as [$key, $value]) {
            try {
                $settings->set($key, $value, null);
                self::fail($key.' '.$value);
            } catch (SettingValidationError $e) {
                self::assertStringContainsString('zwischen', $e->getMessage());
            }
        }
    }
}
