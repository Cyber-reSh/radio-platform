<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;

final class AuthTest extends ApiTestCase
{
    public function testLoginWithCorrectPassword(): void
    {
        $this->createUser('team@example.org', false);
        $body = $this->json('POST', '/api/login', ['email' => 'TEAM@example.org', 'password' => 'ein langes Passwort']);
        $this->assertStatus(200);
        self::assertSame('team@example.org', $body['email']);
        self::assertFalse($body['is_operator']);
        $this->json('GET', '/api/me');
        $this->assertStatus(200);
    }

    public function testWrongPasswordIsExplained(): void
    {
        $this->createUser();
        $body = $this->json('POST', '/api/login', ['email' => 'betrieb@example.org', 'password' => 'falsch']);
        $this->assertStatus(401);
        self::assertSame('invalid_credentials', $body['error']['code']);
        self::assertStringContainsString('Passwort vergessen', $body['error']['message']);
    }

    public function testLoginIsRateLimited(): void
    {
        $this->createUser();
        $this->service(SettingsRegistry::class)->set('auth.login_attempts', 3, null);
        for ($i = 0; $i < 3; ++$i) {
            $this->json('POST', '/api/login', ['email' => 'betrieb@example.org', 'password' => 'falsch'], ['X-Test' => (string) $i]);
            $this->assertStatus(401);
        }
        $body = $this->json('POST', '/api/login', ['email' => 'betrieb@example.org', 'password' => 'ein langes Passwort']);
        $this->assertStatus(429);
        self::assertStringContainsString('Zu viele Versuche. Warte 15 Minuten', $body['error']['message']);
    }

    public function testLogout(): void
    {
        $this->login($this->createUser());
        $this->client->request('POST', '/api/logout');
        $this->assertStatus(204);
        $this->json('GET', '/api/me');
        $this->assertStatus(401);
    }
}
