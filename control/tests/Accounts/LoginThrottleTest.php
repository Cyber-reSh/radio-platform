<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;

/** Die Anmeldesperre zählt je Adresse und je Konto (Issue 61). */
final class LoginThrottleTest extends ApiTestCase
{
    private function signIn(string $email, string $password, string $address): void
    {
        $this->client->request('POST', '/api/login', [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $address], json_encode(['email' => $email, 'password' => $password], \JSON_THROW_ON_ERROR));
    }

    private function limits(int $perAddress, int $perAccount): void
    {
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('auth.login_attempts', $perAddress, null);
        $settings->set('auth.login_account_attempts', $perAccount, null);
    }

    public function testFailuresFromOneAddressDoNotLockOthers(): void
    {
        $this->createUser();
        $this->createUser('zweite@example.org');
        $this->limits(3, 100);
        for ($i = 0; $i < 3; ++$i) {
            $this->signIn('betrieb@example.org', 'falsch', '203.0.113.5');
        }
        $this->signIn('zweite@example.org', 'ein langes Passwort', '203.0.113.6');
        $this->assertStatus(200);
    }

    public function testFailuresFromManyAddressesLockTheAccountOnly(): void
    {
        $this->createUser();
        $this->createUser('zweite@example.org');
        $this->limits(100, 4);
        for ($i = 0; $i < 4; ++$i) {
            $this->signIn('betrieb@example.org', 'falsch', '203.0.113.'.$i);
            $this->assertStatus(401);
        }
        $this->signIn('Betrieb@example.org', 'ein langes Passwort', '203.0.113.99');
        $this->assertStatus(429);
        $this->signIn('zweite@example.org', 'ein langes Passwort', '203.0.113.99');
        $this->assertStatus(200);
    }

    public function testAccountLimitZeroSwitchesTheAccountLockOff(): void
    {
        $this->createUser();
        $this->limits(100, 0);
        for ($i = 0; $i < 6; ++$i) {
            $this->signIn('betrieb@example.org', 'falsch', '203.0.113.'.$i);
        }
        $this->signIn('betrieb@example.org', 'ein langes Passwort', '203.0.113.99');
        $this->assertStatus(200);
    }

    public function testPasswordResetUnlocksTheAccount(): void
    {
        $this->createUser();
        $this->limits(100, 3);
        for ($i = 0; $i < 3; ++$i) {
            $this->signIn('betrieb@example.org', 'falsch', '203.0.113.'.$i);
        }
        $this->json('POST', '/api/password/forgot', ['email' => 'betrieb@example.org']);
        $this->runQueue();
        $token = $this->mailToken('/password/reset#');
        $this->json('POST', '/api/password/reset', ['token' => $token, 'password' => 'ein neues langes Passwort']);
        $this->assertStatus(200);
        $this->signIn('betrieb@example.org', 'ein neues langes Passwort', '203.0.113.99');
        $this->assertStatus(200);
    }

    /** Ein gültiges Konto genügt sonst, um von einer Adresse aus endlos fremde Passwörter zu probieren (Issue 200). */
    public function testASuccessfulLoginKeepsTheFailuresOfTheAddress(): void
    {
        $this->createUser();
        $this->createUser('zweite@example.org');
        $this->limits(3, 100);
        $this->signIn('betrieb@example.org', 'falsch', '203.0.113.5');
        $this->signIn('betrieb@example.org', 'falsch', '203.0.113.5');
        $this->signIn('zweite@example.org', 'ein langes Passwort', '203.0.113.5');
        $this->assertStatus(200);
        $this->signIn('betrieb@example.org', 'falsch', '203.0.113.5');
        $this->assertStatus(401);
        $this->signIn('betrieb@example.org', 'falsch', '203.0.113.5');
        $this->assertStatus(429);
    }

    public function testASuccessfulLoginClearsTheFailuresOfTheAccount(): void
    {
        $this->createUser();
        $this->limits(100, 3);
        foreach (['falsch', 'falsch', 'ein langes Passwort', 'falsch', 'falsch', 'ein langes Passwort'] as $i => $password) {
            $this->signIn('betrieb@example.org', $password, '203.0.113.'.$i);
            $this->assertStatus($password === 'falsch' ? 401 : 200);
        }
    }

    public function testBehindTrustedProxiesTheVisitorAddressCounts(): void
    {
        $before = $_SERVER['TRUSTED_PROXIES'] ?? null;
        $_SERVER['TRUSTED_PROXIES'] = $_ENV['TRUSTED_PROXIES'] = 'REMOTE_ADDR,172.30.0.10/32';
        try {
            self::ensureKernelShutdown();
            $this->client = static::createClient();
            $this->client->disableReboot();
            static::getContainer()->get('cache.app')->clear();
            $this->createUser();
            $this->limits(3, 0);
            $via = static fn (string $visitor): array => ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '172.21.0.4', 'HTTP_X_FORWARDED_FOR' => $visitor.', 172.30.0.10'];
            for ($i = 0; $i < 3; ++$i) {
                $this->client->request('POST', '/api/login', [], [], $via('203.0.113.5'), '{"email":"betrieb@example.org","password":"falsch"}');
            }
            $this->client->request('POST', '/api/login', [], [], $via('203.0.113.6'), '{"email":"betrieb@example.org","password":"ein langes Passwort"}');
            $this->assertStatus(200);
        } finally {
            if ($before === null) {
                unset($_SERVER['TRUSTED_PROXIES'], $_ENV['TRUSTED_PROXIES']);
            } else {
                $_SERVER['TRUSTED_PROXIES'] = $_ENV['TRUSTED_PROXIES'] = $before;
            }
            \Symfony\Component\HttpFoundation\Request::setTrustedProxies([], \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_FOR);
        }
    }
}
