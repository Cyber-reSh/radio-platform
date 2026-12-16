<?php

declare(strict_types=1);

namespace App\Tests\Settings;

use App\Tests\Support\ApiTestCase;

final class SettingsApiTest extends ApiTestCase
{
    public function testOperatorChangesSettingAndSeesValidationMessage(): void
    {
        $this->login($this->createUser());
        $body = $this->json('PATCH', '/api/settings/alerts.source_down_after_seconds', ['value' => 5]);
        $this->assertStatus(422);
        self::assertSame('Der Wert für „Alarm nach Ausfall“ muss zwischen 10 und 3600 Sekunden liegen.', $body['error']['message']);

        $this->json('PATCH', '/api/settings/alerts.source_down_after_seconds', ['value' => 90]);
        $this->assertStatus(200);
        $list = $this->json('GET', '/api/settings');
        $setting = array_values(array_filter($list['settings'], static fn ($s) => $s['key'] === 'alerts.source_down_after_seconds'))[0];
        self::assertSame(90, $setting['value']);
        self::assertSame(60, $setting['default']);
        self::assertFalse($setting['is_default']);

        $audit = $this->json('GET', '/api/audit');
        self::assertSame('setting.changed', $audit['events'][0]['action']);
        self::assertSame('Test Betrieb', $audit['events'][0]['actor']);
    }

    public function testNonOperatorCannotReadSettingsOrAudit(): void
    {
        $this->createUser();
        $this->login($this->createUser('team@example.org', false));
        $this->json('GET', '/api/settings');
        $this->assertStatus(403);
        $this->json('GET', '/api/audit');
        $this->assertStatus(403);
    }
}
