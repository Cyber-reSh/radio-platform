<?php

declare(strict_types=1);

namespace App\Tests\Reports;

use App\Accounts\Domain\Membership;
use App\Reports\Domain\ReportRecipient;
use App\Reports\Domain\ReportShare;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Mail\SpamFolderNotice;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Mime\Email;

/** Versand der Mediadaten einstellen, testen und sich ohne Konto abmelden (Issue 181). */
final class ReportMailApiTest extends ApiTestCase
{
    use ReportFixtures;

    private const URL = '/api/stations/visador/report-mail';

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testPlanAndNextMail(): void
    {
        $this->service(SettingsRegistry::class)->set('reports.mail_send_day', 7, null);
        $this->createStation('visador');
        $this->at('2026-12-10 12:00:00');
        $this->login($this->createUser());

        $plan = $this->json('GET', self::URL);
        self::assertFalse($plan['active'], 'Ohne Zutun geht nichts raus.');
        self::assertSame(7, $plan['send_day'], 'Vorschlag aus der Einstellung');
        self::assertNull($plan['next']);

        $plan = $this->json('PUT', self::URL, ['active' => true, 'send_day' => 12]);
        $this->assertStatus(200);
        self::assertSame(['at' => '2026-12-12T08:00:00+01:00', 'period' => '2026-11'], $plan['next']);
        $plan = $this->json('PUT', self::URL, ['send_day' => 8]);
        self::assertTrue($plan['active']);
        self::assertSame(['at' => '2027-01-08T08:00:00+01:00', 'period' => '2026-12'], $plan['next']);

        $error = $this->json('PUT', self::URL, ['send_day' => 29]);
        $this->assertStatus(422);
        self::assertSame('„Versandtag“ muss zwischen 1 und 28 liegen.', $error['error']['fields']['send_day']);
    }

    /** Vor dem Abschluss des Vormonats gibt es nichts zu verschicken. */
    public function testMailNeverComesBeforeTheMonthIsClosed(): void
    {
        $this->service(SettingsRegistry::class)->set('stats.period_close_delay', 9, null);
        $this->createStation('visador');
        $this->at('2026-12-02 12:00:00');
        $this->login($this->createUser());
        $plan = $this->json('PUT', self::URL, ['active' => true, 'send_day' => 3]);
        self::assertSame(['at' => '2026-12-10T08:00:00+01:00', 'period' => '2026-11'], $plan['next']);
        self::assertSame(10, $plan['earliest_day']);

        // Eine Frist über den Folgemonat hinaus verschiebt den Versand; ausfallen darf er nicht.
        $this->service(SettingsRegistry::class)->set('stats.period_close_delay', 40, null);
        self::assertSame(['at' => '2026-12-11T08:00:00+01:00', 'period' => '2026-10'], $this->json('GET', self::URL)['next']);
    }

    public function testRecipients(): void
    {
        $this->service(SettingsRegistry::class)->set('reports.mail_max_recipients', 2, null);
        $this->createStation('visador');
        $this->login($this->createUser());

        $plan = $this->json('POST', self::URL.'/recipients', ['email' => 'Werbung@Autohaus.example']);
        $this->assertStatus(201);
        self::assertSame('werbung@autohaus.example', $plan['recipients'][0]['email']);
        self::assertArrayNotHasKey('token', $plan['recipients'][0]);
        $error = $this->json('POST', self::URL.'/recipients', ['email' => 'werbung@autohaus.example']);
        $this->assertStatus(409);
        self::assertSame('werbung@autohaus.example steht schon in der Liste.', $error['error']['message']);
        $this->json('POST', self::URL.'/recipients', ['email' => 'kein-at-zeichen']);
        $this->assertStatus(422);
        $this->json('POST', self::URL.'/recipients', ['email' => 'kontakt@moebel.example']);
        $error = $this->json('POST', self::URL.'/recipients', ['email' => 'dritte@moebel.example']);
        $this->assertStatus(409);
        self::assertStringContainsString('höchstens 2 Empfänger', $error['error']['message']);

        $plan = $this->json('DELETE', self::URL.'/recipients/'.$plan['recipients'][0]['id']);
        $this->assertStatus(200);
        self::assertCount(1, $plan['recipients']);
    }

    public function testTestMailGoesToTheOwnAccount(): void
    {
        $this->closedNovember($this->createStation('visador'));
        $this->login($this->createUser());
        $answer = $this->json('POST', self::URL.'/test');
        $this->assertStatus(202);
        self::assertStringEndsWith(SpamFolderNotice::TEXT, $answer['message']);
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('betrieb@example.org', $mail->getTo()[0]->getAddress());
        self::assertFalse($mail->getHeaders()->has('List-Unsubscribe'));
        self::assertStringContainsString('Das ist ein Testversand.', $this->mailText());
    }

    public function testTestMailNeedsAClosedMonth(): void
    {
        $this->createStation('visador');
        $this->login($this->createUser());
        $error = $this->json('POST', self::URL.'/test');
        $this->assertStatus(409);
        self::assertStringContainsString('noch kein Monat abgeschlossen', $error['error']['message']);
    }

    public function testUnsubscribeWithoutAccount(): void
    {
        $token = $this->recipientToken();
        $header = ['X-Link-Token' => $token];
        self::assertSame(['station' => 'Visador Radio', 'email' => 'werbung@autohaus.example', 'subscribed' => true], $this->json('GET', '/api/report-mail', null, $header));

        $answer = $this->json('PUT', '/api/report-mail', ['subscribed' => false], $header);
        $this->assertStatus(200);
        self::assertFalse($answer['subscribed']);

        // Der Sender kann die Adresse weder wieder aufnehmen noch über den Umweg Löschen neu eintragen.
        $this->login($this->createUser());
        $plan = $this->json('GET', self::URL);
        self::assertNotNull($plan['recipients'][0]['unsubscribed_at']);
        $error = $this->json('POST', self::URL.'/recipients', ['email' => 'werbung@autohaus.example']);
        $this->assertStatus(409);
        self::assertStringContainsString('hat sich von den Mediadaten abgemeldet', $error['error']['message']);
        $this->json('DELETE', self::URL.'/recipients/'.$plan['recipients'][0]['id']);
        $this->assertStatus(409);

        self::assertTrue($this->json('PUT', '/api/report-mail', ['subscribed' => true], $header)['subscribed']);
    }

    /** Mailprogramme melden mit einem einzigen Aufruf ab, ohne Kopfzeile und ohne JSON (RFC 8058). */
    public function testOneClickUnsubscribe(): void
    {
        $token = $this->recipientToken();
        $this->client->request('GET', '/api/report-mail/unsubscribe/'.$token);
        self::assertNotSame(204, $this->client->getResponse()->getStatusCode(), 'Vorabruf eines Links meldet niemanden ab.');
        $this->client->request('POST', '/api/report-mail/unsubscribe/'.$token, ['List-Unsubscribe' => 'One-Click']);
        $this->assertStatus(204);
        self::assertFalse($this->json('GET', '/api/report-mail', null, ['X-Link-Token' => $token])['subscribed']);
        $this->client->request('POST', '/api/report-mail/unsubscribe/'.str_repeat('a', 64));
        $this->assertStatus(404);
    }

    public function testOnlyTheStationAdminSeesRecipients(): void
    {
        $station = $this->createStation('visador');
        $this->json('GET', self::URL);
        $this->assertStatus(401);
        // Werbekunden sehen den Sender selbst nicht und bekommen deshalb 404.
        foreach ([Membership::ROLE_STATION_TEAM => 403, Membership::ROLE_ADVERTISER => 404] as $role => $status) {
            $user = $this->createUser($role.'@example.org', false);
            $this->addMember($user, $this->fresh($station), $role);
            $this->login($user);
            $this->json('GET', self::URL);
            $this->assertStatus($status);
        }
    }

    /** Links aus Monatsmails tragen die Adresse des Empfängers; das übrige Team sieht nur die von Hand angelegten. */
    public function testLinksFromMailsAreForTheStationAdminOnly(): void
    {
        $station = $this->createStation('visador');
        $now = new \DateTimeImmutable();
        $this->em()->persist(new ReportShare($station, '2026-11', str_repeat('a', 64), $now->modify('+1 day'), 'Monatsmail', $now, 'werbung@autohaus.example', true));
        $this->em()->persist(new ReportShare($station, '2026-11', str_repeat('b', 64), $now->modify('+1 day'), 'betrieb@example.org', $now, 'Möbelhaus'));
        $this->em()->flush();
        foreach ([Membership::ROLE_STATION_TEAM => ['Möbelhaus'], Membership::ROLE_STATION_ADMIN => ['Möbelhaus', 'werbung@autohaus.example']] as $role => $expected) {
            $user = $this->createUser($role.'@example.org', false);
            $this->addMember($user, $this->fresh($station), $role);
            $this->login($user);
            $shares = $this->json('GET', '/api/stations/visador/shares')['shares'];
            self::assertEqualsCanonicalizing($expected, array_column($shares, 'label'), $role);
        }
    }

    private function recipientToken(): string
    {
        $station = $this->createStation('visador');
        $recipient = new ReportRecipient($station, 'werbung@autohaus.example', 'betrieb@example.org', new \DateTimeImmutable('2026-11-01 00:00:00'));
        $this->em()->persist($recipient);
        $this->em()->flush();

        return $recipient->token();
    }
}
