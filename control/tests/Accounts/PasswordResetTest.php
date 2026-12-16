<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\SpamFolderNotice;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class PasswordResetTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testForgotPasswordAnswersSameForUnknownEmail(): void
    {
        $this->createUser();
        $known = $this->json('POST', '/api/password/forgot', ['email' => 'betrieb@example.org']);
        $this->assertStatus(202);
        self::assertEmailCount(1);
        $unknown = $this->json('POST', '/api/password/forgot', ['email' => 'niemand@example.org']);
        $this->assertStatus(202);
        self::assertSame(str_replace('betrieb@', 'X@', $known['message']), str_replace('niemand@', 'X@', $unknown['message']));
        self::assertStringEndsWith(SpamFolderNotice::TEXT, $known['message']);
        self::assertEmailCount(0);
    }

    public function testResetTokenWorksOnceAndExpires(): void
    {
        $clock = new MockClock('2026-12-16 10:00:00');
        Clock::set($clock);
        $this->service(SettingsRegistry::class)->set('auth.password_reset_ttl_minutes', 10, null);
        $this->createUser();
        $this->json('POST', '/api/password/forgot', ['email' => 'betrieb@example.org']);
        preg_match('~/password/reset/([a-f0-9]{64})~', (string) self::getMailerMessage()?->getTextBody(), $m);
        self::assertStringContainsString('gilt 10 Minuten', (string) self::getMailerMessage()?->getTextBody());

        $this->json('POST', '/api/password/reset', ['token' => $m[1], 'password' => 'ein neues langes Passwort']);
        $this->assertStatus(200);
        $this->json('POST', '/api/password/reset', ['token' => $m[1], 'password' => 'noch ein anderes Passwort']);
        $this->assertStatus(404);
        $this->json('POST', '/api/login', ['email' => 'betrieb@example.org', 'password' => 'ein neues langes Passwort']);
        $this->assertStatus(200);

        $this->json('POST', '/api/password/forgot', ['email' => 'betrieb@example.org']);
        preg_match('~/password/reset/([a-f0-9]{64})~', (string) self::getMailerMessage(0)?->getTextBody(), $m2);
        $clock->modify('+11 minutes');
        $body = $this->json('POST', '/api/password/reset', ['token' => $m2[1], 'password' => 'noch ein anderes Passwort']);
        $this->assertStatus(404);
        self::assertStringContainsString('Passwort vergessen', $body['error']['message']);
    }
}
