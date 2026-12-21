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

    public function testOlderLinksStopWorkingAfterANewRequestAndAfterTheReset(): void
    {
        $this->createUser();
        $this->json('POST', '/api/password/forgot', ['email' => 'betrieb@example.org']);
        $first = $this->mailToken('/password/reset#');
        $this->json('POST', '/api/password/forgot', ['email' => 'betrieb@example.org']);
        $second = $this->mailToken('/password/reset#');
        self::assertNotSame($first, $second);

        $this->json('POST', '/api/password/reset', ['token' => $first, 'password' => 'ein neues langes Passwort']);
        $this->assertStatus(404);

        $this->json('POST', '/api/password/forgot', ['email' => 'betrieb@example.org']);
        $third = $this->mailToken('/password/reset#');
        // Der zweite Link war noch offen, ist aber mit der dritten Anfrage verfallen.
        $this->json('POST', '/api/password/reset', ['token' => $second, 'password' => 'ein neues langes Passwort']);
        $this->assertStatus(404);
        $this->json('POST', '/api/password/reset', ['token' => $third, 'password' => 'ein neues langes Passwort']);
        $this->assertStatus(200);
    }

    public function testResetEndsOpenLinksOfTheSameAccountOnly(): void
    {
        $this->createUser();
        $this->createUser('zweite@example.org');
        $this->json('POST', '/api/password/forgot', ['email' => 'zweite@example.org']);
        $otherToken = $this->mailToken('/password/reset#');
        $this->json('POST', '/api/password/forgot', ['email' => 'betrieb@example.org']);
        $token = $this->mailToken('/password/reset#');
        $this->json('POST', '/api/password/reset', ['token' => $token, 'password' => 'ein neues langes Passwort']);
        $this->assertStatus(200);
        $this->json('POST', '/api/password/reset', ['token' => $otherToken, 'password' => 'ein anderes langes Passwort']);
        $this->assertStatus(200);
    }

    public function testResetTokenWorksOnceAndExpires(): void
    {
        $clock = new MockClock('2026-12-16 10:00:00');
        Clock::set($clock);
        $this->service(SettingsRegistry::class)->set('auth.password_reset_ttl_minutes', 10, null);
        $this->createUser();
        $this->json('POST', '/api/password/forgot', ['email' => 'betrieb@example.org']);
        $token = $this->mailToken('/password/reset#');
        self::assertStringContainsString('gilt 10 Minuten', $this->mailText());

        $this->json('POST', '/api/password/reset', ['token' => $token, 'password' => 'ein neues langes Passwort']);
        $this->assertStatus(200);
        $this->json('POST', '/api/password/reset', ['token' => $token, 'password' => 'noch ein anderes Passwort']);
        $this->assertStatus(404);
        $this->json('POST', '/api/login', ['email' => 'betrieb@example.org', 'password' => 'ein neues langes Passwort']);
        $this->assertStatus(200);

        $this->json('POST', '/api/password/forgot', ['email' => 'betrieb@example.org']);
        $token2 = $this->mailToken('/password/reset#', 0);
        $clock->modify('+11 minutes');
        $body = $this->json('POST', '/api/password/reset', ['token' => $token2, 'password' => 'noch ein anderes Passwort']);
        $this->assertStatus(404);
        self::assertStringContainsString('Passwort vergessen', $body['error']['message']);
    }
}
