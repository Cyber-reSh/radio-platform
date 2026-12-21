<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Accounts\Domain\Invitation;
use App\Accounts\Domain\Membership;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\SpamFolderNotice;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mime\Email;

final class InvitationTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        Clock::set(new \Symfony\Component\Clock\NativeClock());
        parent::tearDown();
    }

    public function testInvitationMailIsSentAndResponseContainsSpamNotice(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $body = $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'station_admin', 'station' => 'visador']);
        $this->assertStatus(201);
        self::assertStringEndsWith(SpamFolderNotice::TEXT, $body['message']);
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringContainsString('ins Team von Visador Radio', (string) $mail->getTextBody());
        self::assertMatchesRegularExpression('~https://app\.radio\.localhost/invite#[a-f0-9]{64}~', (string) $mail->getTextBody());
    }

    public function testAcceptCreatesAccountWithMembership(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'station_team', 'station' => 'visador']);
        $token = $this->mailToken('/invite#');
        $this->client->request('POST', '/api/logout');

        $info = $this->json('GET', '/api/invitation', null, ['X-Link-Token' => $token]);
        self::assertSame('Visador Radio', $info['station']);
        self::assertSame('Sender-Team', $info['role_label']);
        $me = $this->json('POST', '/api/invitation/accept', ['name' => 'Neu', 'password' => 'ein langes Passwort'], ['X-Link-Token' => $token]);
        $this->assertStatus(201);
        self::assertSame([['station' => 'visador', 'station_name' => 'Visador Radio', 'role' => 'station_team']], $me['memberships']);

        $this->json('POST', '/api/invitation/accept', ['name' => 'Neu', 'password' => 'ein langes Passwort'], ['X-Link-Token' => $token]);
        $this->assertStatus(404);
    }

    public function testStationAdminCannotInviteForOtherStation(): void
    {
        $this->createUser();
        $admin = $this->createUser('admin@example.org', false);
        $this->addMember($admin, $this->createStation(), Membership::ROLE_STATION_ADMIN);
        $this->createStation('luebeck', 'Radio Lübeck');
        $this->login($admin);
        $body = $this->json('POST', '/api/invitations', ['email' => 'x@example.org', 'role' => 'station_team', 'station' => 'luebeck']);
        $this->assertStatus(404);
        self::assertStringContainsString('Den Sender „luebeck“ gibt es nicht', $body['error']['message']);
        $this->json('POST', '/api/invitations', ['email' => 'x@example.org', 'role' => 'operator']);
        $this->assertStatus(403);
    }

    public function testExpiredInvitationIsRejected(): void
    {
        $clock = new MockClock('2026-12-16 10:00:00');
        Clock::set($clock);
        $this->service(SettingsRegistry::class)->set('auth.invitation_ttl_hours', 1, null);
        $this->login($this->createUser());
        $body = $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'operator']);
        $this->assertStatus(201);
        self::assertStringContainsString('1 Stunden', $body['message']);
        self::assertStringContainsString('Der Link gilt 1 Stunden', $this->mailText());
        $invitation = $this->em()->getRepository(Invitation::class)->findOneBy(['email' => 'neu@example.org']);
        self::assertNotNull($invitation);
        self::assertEquals($clock->now()->modify('+1 hour'), $invitation->expiresAt());
        $token = $this->mailToken('/invite#');

        $clock->modify('+61 minutes');
        $this->client->request('POST', '/api/logout');
        $this->json('GET', '/api/invitation', null, ['X-Link-Token' => $token]);
        $this->assertStatus(404);
    }

    /** Das Token steht im Fragment des Links und geht als Kopfzeile an die API, damit es in keinem Zugriffsprotokoll landet (Issue 71). */
    public function testTokenTravelsInAHeaderAndOldLinksKeepWorking(): void
    {
        $this->login($this->createUser());
        $this->json('POST', '/api/invitations', ['email' => 'neu@example.org', 'role' => 'operator']);
        $this->assertStatus(201);
        $token = $this->mailToken('/invite#');
        $this->client->request('POST', '/api/logout');

        $missing = $this->json('GET', '/api/invitation');
        $this->assertStatus(404);
        self::assertStringContainsString('unvollständig', $missing['error']['message']);
        $this->json('GET', '/api/invitation', null, ['X-Link-Token' => 'kein-token']);
        $this->assertStatus(404);

        // Links aus älteren Mails tragen das Token im Pfad; die Oberfläche ruft dafür weiter die alte Adresse auf.
        $old = $this->json('GET', '/api/invitations/'.$token);
        $this->assertStatus(200);
        self::assertSame('neu@example.org', $old['email']);
    }

    public function testExistingUserIsAddedDirectly(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->createUser('vorhanden@example.org', false);
        $body = $this->json('POST', '/api/invitations', ['email' => 'vorhanden@example.org', 'role' => 'station_team', 'station' => 'visador']);
        $this->assertStatus(201);
        self::assertStringContainsString('gehört jetzt zum Team', $body['message']);
        self::assertStringEndsWith(SpamFolderNotice::TEXT, $body['message']);
        $this->json('POST', '/api/invitations', ['email' => 'vorhanden@example.org', 'role' => 'station_team', 'station' => 'visador']);
        $this->assertStatus(409);
    }
}
