<?php

declare(strict_types=1);

namespace App\Tests\Player;

use App\Accounts\Domain\Membership;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/** Öffentlicher Sendeplan (Issue 180): je Sender einschaltbar, als JSON und als einbettbare Seite. */
final class PublicScheduleControllerTest extends ApiTestCase
{
    private const HOST = ['Host' => 'visador.listen.radio.localhost'];
    private const PUBLICATION = '/api/stations/visador/programme/publication';

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        // Dienstag, 10:30 Uhr.
        Clock::set(new MockClock('2026-12-01 10:30:00', 'Europe/Berlin'));
        $this->station = $this->createStation('visador');
        $this->login($this->createUser());
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    /** @param list<array<string, mixed>> $slots */
    private function show(string $name, array $slots, ?string $description = null): string
    {
        $data = $this->json('POST', '/api/stations/visador/shows', ['name' => $name, 'description' => $description, 'slots' => $slots]);
        $this->assertStatus(201);

        return $data['id'];
    }

    private function publish(bool $public = true): void
    {
        $this->json('PATCH', self::PUBLICATION, ['public' => $public]);
        $this->assertStatus(200);
    }

    private function page(string $query = ''): string
    {
        $this->client->request('GET', '/player/schedule'.$query, server: ['HTTP_HOST' => self::HOST['Host']]);

        return (string) $this->client->getResponse()->getContent();
    }

    private function header(string $name): string
    {
        return (string) $this->client->getResponse()->headers->get($name);
    }

    public function testStaysPrivateUntilTheStationPublishesIt(): void
    {
        $this->show('Frühstück', [['weekday' => 2, 'start' => '06:00', 'end' => '10:00']]);
        self::assertSame([
            'public' => false,
            'url' => 'https://visador.listen.radio.localhost/player/schedule',
            'json_url' => 'https://visador.listen.radio.localhost/player/schedule.json',
            'days' => 7,
        ], $this->json('GET', self::PUBLICATION));

        $body = $this->json('GET', '/player/schedule.json', null, self::HOST);
        $this->assertStatus(404);
        self::assertSame('schedule_not_public', $body['error']['code']);
        self::assertSame('Visador Radio zeigt seinen Sendeplan gerade nicht öffentlich. Der Sender schaltet ihn in der Verwaltung im Reiter „Sendeplan“ frei.', $body['error']['message']);
        self::assertSame('*', $this->header('Access-Control-Allow-Origin'));

        $html = $this->page();
        $this->assertStatus(404);
        self::assertStringContainsString('gerade nicht öffentlich', $html);
        self::assertStringNotContainsString('Frühstück', $html);
        self::assertStringContainsString('text/html', $this->header('Content-Type'));

        $this->publish();
        $this->json('GET', '/player/schedule.json', null, self::HOST);
        $this->assertStatus(200);
        $this->publish(false);
        $this->json('GET', '/player/schedule.json', null, self::HOST);
        $this->assertStatus(404, 'Wieder abgeschaltet');
    }

    public function testJsonCoversTheConfiguredDays(): void
    {
        $this->show('Frühstück', [['weekday' => 2, 'start' => '06:00', 'end' => '10:00'], ['weekday' => 3, 'start' => '06:00', 'end' => '10:00']], 'Musik und Gäste');
        $this->show('Spätschicht', [['weekday' => 1, 'start' => '23:00', 'end' => '01:00']]);
        $this->publish();
        $body = $this->json('GET', '/player/schedule.json', null, self::HOST);
        self::assertSame(['name' => 'Visador Radio'], $body['station']);
        self::assertSame(['2026-12-01', '2026-12-07', 'Europe/Berlin'], [$body['from'], $body['to'], $body['time_zone']]);
        self::assertSame([
            ['name' => 'Spätschicht', 'description' => null, 'start' => '2026-11-30T23:00:00+01:00', 'end' => '2026-12-01T01:00:00+01:00'],
            ['name' => 'Frühstück', 'description' => 'Musik und Gäste', 'start' => '2026-12-01T06:00:00+01:00', 'end' => '2026-12-01T10:00:00+01:00'],
            ['name' => 'Frühstück', 'description' => 'Musik und Gäste', 'start' => '2026-12-02T06:00:00+01:00', 'end' => '2026-12-02T10:00:00+01:00'],
            ['name' => 'Spätschicht', 'description' => null, 'start' => '2026-12-07T23:00:00+01:00', 'end' => '2026-12-08T01:00:00+01:00'],
        ], $body['shows']);
        self::assertStringContainsString('max-age=60', $this->header('Cache-Control'));
        self::assertSame('*', $this->header('Access-Control-Allow-Origin'));
        self::assertSame('', $this->header('Set-Cookie'));

        $this->service(SettingsRegistry::class)->set('player.schedule_days', 1, null);
        $this->service(SettingsRegistry::class)->set('player.schedule_cache_seconds', 5, null);
        $body = $this->json('GET', '/player/schedule.json', null, self::HOST);
        self::assertSame('2026-12-01', $body['to']);
        self::assertCount(2, $body['shows']);
        self::assertStringContainsString('max-age=5', $this->header('Cache-Control'));
    }

    public function testPageMarksTheRunningShowAndEscapesNames(): void
    {
        $this->show('Rock & <b>Roll</b>', [['weekday' => 2, 'start' => '10:00', 'end' => '12:00']], 'Laut <script>alert(1)</script>');
        $this->show('Abendrot', [['weekday' => 3, 'start' => '18:00', 'end' => '20:00']]);
        $this->publish();
        $html = $this->page();
        $this->assertStatus(200);
        self::assertStringContainsString('Rock &amp; &lt;b&gt;Roll&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>Roll', $html);
        self::assertStringNotContainsString('<script>alert(1)', $html);
        self::assertSame(1, preg_match_all('~<li[^>]*data-state="now"~', $html), 'Genau eine laufende Sendung');
        self::assertStringContainsString('10:00–12:00', $html);
        foreach (['Heute, 1. Dezember', 'Morgen, 2. Dezember', 'Donnerstag, 3. Dezember', 'Keine Sendung im Plan'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringContainsString('frame-ancestors *', $this->header('Content-Security-Policy'));
        self::assertStringContainsString("default-src 'none'", $this->header('Content-Security-Policy'));
        self::assertSame('', $this->header('X-Frame-Options'));

        $script = explode('</script>', explode('<script>', $html)[1] ?? '')[0];
        self::assertNotSame('', $script);
        self::assertStringContainsString("script-src 'sha256-".base64_encode(hash('sha256', $script, true))."'", $this->header('Content-Security-Policy'), 'Die Richtlinie erlaubt genau dieses Skript');
    }

    public function testPageFollowsTheChosenTheme(): void
    {
        $this->publish();
        foreach (['' => 'auto', '?theme=light' => 'light', '?theme=dark' => 'dark', '?theme=neon' => 'auto'] as $query => $theme) {
            self::assertStringContainsString('data-theme="'.$theme.'"', $this->page($query), $query);
        }
    }

    public function testOnlyStationAdminsPublish(): void
    {
        $team = $this->createUser('team@example.org', operator: false);
        $this->addMember($team, $this->fresh($this->station), Membership::ROLE_STATION_TEAM);
        $this->login($team);
        $this->json('GET', self::PUBLICATION);
        $this->assertStatus(200);
        $this->json('PATCH', self::PUBLICATION, ['public' => true]);
        $this->assertStatus(403);
        $this->json('GET', '/player/schedule.json', null, self::HOST);
        $this->assertStatus(404);
    }
}
