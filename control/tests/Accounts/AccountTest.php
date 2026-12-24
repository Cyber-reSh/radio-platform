<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Settings\Application\SettingsRegistry;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\BrowserKit\Cookie;

/** „Mein Konto“ (Issue 175): Name, Passwort und Sitzungen. */
final class AccountTest extends ApiTestCase
{
    private const PASSWORD = 'ein langes Passwort';

    public function testNameCanBeChanged(): void
    {
        $this->login($this->createUser());
        $me = $this->json('PATCH', '/api/account', ['name' => 'Neuer Name']);
        $this->assertStatus(200);
        self::assertSame('Neuer Name', $me['name']);
        self::assertSame('Neuer Name', $this->json('GET', '/api/me')['name']);
        $this->json('PATCH', '/api/account', ['name' => ' ']);
        $this->assertStatus(422);
    }

    public function testNewPasswordKeepsThisSessionAndEndsTheOthers(): void
    {
        $this->createUser();
        $other = $this->session();
        $own = $this->session();
        $this->json('POST', '/api/account/password', ['current_password' => self::PASSWORD, 'password' => 'ein ganz anderes Passwort']);
        $this->assertStatus(200);
        $this->json('GET', '/api/me');
        $this->assertStatus(200, 'Wer das Passwort ändert, bleibt angemeldet.');
        $this->resume($other);
        $this->json('GET', '/api/me');
        $this->assertStatus(401);
        self::assertNotSame($other->getValue(), $own->getValue());

        $this->client->getCookieJar()->clear();
        $this->json('POST', '/api/login', ['email' => 'betrieb@example.org', 'password' => self::PASSWORD]);
        $this->assertStatus(401);
        $this->json('POST', '/api/login', ['email' => 'betrieb@example.org', 'password' => 'ein ganz anderes Passwort']);
        $this->assertStatus(200);
    }

    public function testNewPasswordNeedsTheOldOneAndFollowsTheRules(): void
    {
        $this->login($this->createUser());
        $body = $this->json('POST', '/api/account/password', ['current_password' => 'falsch', 'password' => 'ein ganz anderes Passwort']);
        $this->assertStatus(422);
        self::assertStringContainsString('Passwort vergessen', $body['error']['fields']['current_password']);
        $body = $this->json('POST', '/api/account/password', ['current_password' => self::PASSWORD, 'password' => 'kurz']);
        $this->assertStatus(422);
        self::assertArrayHasKey('password', $body['error']['fields']);
        $body = $this->json('POST', '/api/account/password', ['current_password' => self::PASSWORD, 'password' => self::PASSWORD]);
        $this->assertStatus(422);
        self::assertStringContainsString('schon dein Passwort', $body['error']['message']);
    }

    public function testGuessingTheOldPasswordIsLimited(): void
    {
        $this->service(SettingsRegistry::class)->set('auth.login_attempts', 3, null);
        $this->login($this->createUser());
        for ($i = 0; $i < 3; ++$i) {
            $this->json('POST', '/api/account/password', ['current_password' => 'falsch', 'password' => 'ein ganz anderes Passwort']);
            $this->assertStatus(422);
        }
        $this->json('POST', '/api/account/password', ['current_password' => self::PASSWORD, 'password' => 'ein ganz anderes Passwort']);
        $this->assertStatus(429);
    }

    public function testOtherSessionsCanBeEnded(): void
    {
        $this->createUser();
        $other = $this->session();
        $own = $this->session();
        $this->json('DELETE', '/api/account/other-sessions');
        $this->assertStatus(200);
        $this->json('GET', '/api/me');
        $this->assertStatus(200);
        $this->resume($other);
        $this->json('GET', '/api/me');
        $this->assertStatus(401);
        $this->resume($own);
        $this->json('GET', '/api/me');
        $this->assertStatus(200);
    }

    /** Meldet an und gibt das Cookie der neuen Sitzung zurück. */
    private function session(): Cookie
    {
        $this->client->getCookieJar()->clear();
        $this->json('POST', '/api/login', ['email' => 'betrieb@example.org', 'password' => self::PASSWORD]);
        $this->assertStatus(200);
        $cookies = $this->client->getCookieJar()->all();
        self::assertCount(1, $cookies);

        return $cookies[0];
    }

    private function resume(Cookie $cookie): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($cookie);
    }
}
