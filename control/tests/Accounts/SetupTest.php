<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Accounts\Application\SetupCode;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Domain\AuditEvent;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Bundle\FrameworkBundle\Console\Application;

final class SetupTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->service(SetupCode::class)->consume();
    }

    public function testWithoutOperatorEveryPageRedirectsToSetup(): void
    {
        $this->client->request('GET', '/stations');
        self::assertResponseRedirects('/setup');
    }

    public function testExemptPathsStayReachableDuringSetup(): void
    {
        $this->client->request('GET', '/healthz');
        $this->assertStatus(200);
        $this->json('GET', '/api/me');
        $this->assertStatus(401);
        $this->client->request('GET', '/setup');
        self::assertNotSame(302, $this->responseStatus());
    }

    public function testExemptPathsFollowSetting(): void
    {
        $this->service(SettingsRegistry::class)->set('setup.exempt_paths', ['/healthz', '/api/'], null);
        $this->client->request('GET', '/status/visador/currentsong');
        self::assertResponseRedirects('/setup');
    }

    public function testSetupWithWrongCodeIsRejected(): void
    {
        $body = $this->json('POST', '/api/setup', ['code' => 'FALSCH', 'name' => 'A', 'email' => 'a@example.org', 'password' => 'ein langes Passwort']);
        $this->assertStatus(403);
        self::assertSame('setup_code_invalid', $body['error']['code']);
        self::assertStringContainsString('bin/console app:setup-code', $body['error']['message']);
    }

    public function testSetupCreatesLoggedInOperatorAndAudits(): void
    {
        $code = $this->service(SetupCode::class)->current();
        $body = $this->json('POST', '/api/setup', ['code' => strtolower($code), 'name' => 'Mia Betrieb', 'email' => 'Mia@Example.org', 'password' => 'ein langes Passwort']);
        $this->assertStatus(201);
        self::assertTrue($body['is_operator']);
        self::assertSame('mia@example.org', $body['email']);

        $me = $this->json('GET', '/api/me');
        $this->assertStatus(200);
        self::assertSame('Mia Betrieb', $me['name']);
        self::assertNotNull($this->em()->getRepository(AuditEvent::class)->findOneBy(['action' => 'setup.completed']));
    }

    public function testSetupIsGoneOnceOperatorExists(): void
    {
        $this->createUser();
        $this->client->request('GET', '/setup');
        $this->assertStatus(404);
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Seite nicht gefunden', $page);
        self::assertStringContainsString('Zur Übersicht', $page);
        $this->json('POST', '/api/setup', ['code' => 'X']);
        $this->assertStatus(404);
    }

    public function testSetupEnforcesPasswordPolicy(): void
    {
        $code = $this->service(SetupCode::class)->current();
        $body = $this->json('POST', '/api/setup', ['code' => $code, 'name' => 'A', 'email' => 'a@example.org', 'password' => 'elf Zeichen']);
        $this->assertStatus(422);
        self::assertStringContainsString('mindestens 12 Zeichen', $body['error']['message']);
    }

    public function testPasswordPolicyFollowsSetting(): void
    {
        $this->service(SettingsRegistry::class)->set('auth.password_min_length', 20, null);
        $code = $this->service(SetupCode::class)->current();
        $body = $this->json('POST', '/api/setup', ['code' => $code, 'name' => 'A', 'email' => 'a@example.org', 'password' => 'ein langes Passwort']);
        $this->assertStatus(422);
        self::assertStringContainsString('mindestens 20 Zeichen', $body['error']['message']);
    }

    public function testSetupCodeCommandPrintsSameCodeTwice(): void
    {
        $application = new Application(self::bootKernel());
        $first = new CommandTester($application->find('app:setup-code'));
        $first->execute([]);
        $second = new CommandTester($application->find('app:setup-code'));
        $second->execute([]);
        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{24}$/', trim($first->getDisplay()));
        self::assertSame($first->getDisplay(), $second->getDisplay());
    }
}
