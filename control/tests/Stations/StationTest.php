<?php

declare(strict_types=1);

namespace App\Tests\Stations;

use App\Accounts\Domain\Membership;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Domain\AuditEvent;
use App\Tests\Support\ApiTestCase;

final class StationTest extends ApiTestCase
{
    public function testOperatorCreatesStationWithAllTemplateStreamsAndPort(): void
    {
        $this->login($this->createUser());
        $body = $this->json('POST', '/api/stations', ['slug' => 'visador', 'name' => 'Visador Radio']);
        $this->assertStatus(201);
        self::assertSame(8100, $body['harbor_port']);
        self::assertSame(3, $body['streams']);
        $second = $this->json('POST', '/api/stations', ['slug' => 'wismar-fm', 'name' => 'wismar.fm']);
        self::assertSame(8102, $second['harbor_port']);

        $streams = $this->json('GET', '/api/stations/visador/streams')['streams'];
        self::assertSame(['aac-low', 'aac-high', 'mp3'], array_column($streams, 'template'));
        self::assertSame('/visador/aac-low', $streams[0]['mount']);
        // Hörer-Adresse je Sender (OUT_DOMAIN aus .env.test), daneben die bisherige Adresse unter dem Plattform-Host.
        self::assertSame('https://visador.listen.radio.localhost/aac-low?src=web', $streams[0]['urls'][0]['url']);
        self::assertSame('https://visador.listen.radio.localhost/mp3.m3u', $streams[2]['playlists']['m3u']);
        self::assertSame('http://visador.listen.radio.localhost/mp3', $streams[2]['url_http']);
        self::assertSame('https://stream.radio.localhost/visador/mp3', $streams[2]['legacy']['url']);
        self::assertSame('https://stream.radio.localhost/visador/mp3.pls', $streams[2]['legacy']['pls']);
        self::assertFalse($streams[2]['shoutcast']);
        self::assertNull($streams[2]['shoutcast_urls']);
    }

    public function testShoutcastSwitchGivesShoutcastAddresses(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $aac = $this->json('PATCH', '/api/stations/visador/streams/aac-high', ['shoutcast' => true]);
        $this->assertStatus(200);
        self::assertTrue($aac['shoutcast']);
        self::assertSame(1, $aac['shoutcast_urls']['sid']);
        self::assertSame('https://visador.listen.radio.localhost/;', $aac['shoutcast_urls']['stream']);

        // MP3 kommt bei Shoutcast zuerst: Damit wird MP3 sid 1 und AAC sid 2.
        $mp3 = $this->json('PATCH', '/api/stations/visador/streams/mp3', ['shoutcast' => true]);
        self::assertSame(1, $mp3['shoutcast_urls']['sid']);
        $streams = array_column($this->json('GET', '/api/stations/visador/streams')['streams'], null, 'template');
        self::assertSame(2, $streams['aac-high']['shoutcast_urls']['sid']);
        self::assertSame('https://visador.listen.radio.localhost/stream/2/', $streams['aac-high']['shoutcast_urls']['stream']);
        self::assertSame('https://visador.listen.radio.localhost/listen.pls?sid=2', $streams['aac-high']['shoutcast_urls']['pls']);
        self::assertSame('http://visador.listen.radio.localhost/;', $streams['mp3']['shoutcast_urls']['stream_http']);

        $body = $this->json('PATCH', '/api/stations/visador/streams/mp3', ['shoutcast' => 'ja']);
        $this->assertStatus(422);
        self::assertStringContainsString('Shoutcast-kompatibel', $body['error']['message']);
    }

    public function testSlugMustBeUniqueAndValid(): void
    {
        $this->login($this->createUser());
        $body = $this->json('POST', '/api/stations', ['slug' => 'Radio Lübeck', 'name' => 'Radio Lübeck']);
        $this->assertStatus(422);
        self::assertStringContainsString('Kleinbuchstaben, Ziffern und Bindestriche', $body['error']['message']);
        $this->json('POST', '/api/stations', ['slug' => 'luebeck', 'name' => 'Radio Lübeck']);
        $body = $this->json('POST', '/api/stations', ['slug' => 'luebeck', 'name' => 'Noch eins']);
        $this->assertStatus(409);
        self::assertStringContainsString('„luebeck“ ist schon vergeben', $body['error']['message']);
    }

    public function testMp3StreamIsPassthroughForMp3Source(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->json('PATCH', '/api/stations/visador', ['source_codec' => 'mp3', 'source_bitrate' => 112]);
        $streams = array_column($this->json('GET', '/api/stations/visador/streams')['streams'], null, 'template');
        self::assertTrue($streams['mp3']['passthrough']);
        self::assertSame(112, $streams['mp3']['bitrate']);
        self::assertFalse($streams['aac-low']['passthrough']);
        self::assertFalse($streams['aac-high']['passthrough']);
        self::assertSame(48, $streams['aac-low']['bitrate']);
    }

    public function testAacSourceIsNeverPassthroughForMp3(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->json('PATCH', '/api/stations/visador', ['source_codec' => 'aac', 'source_bitrate' => 128]);
        $streams = array_column($this->json('GET', '/api/stations/visador/streams')['streams'], null, 'template');
        self::assertFalse($streams['mp3']['passthrough']);
        self::assertSame(128, $streams['mp3']['bitrate']);
    }

    public function testPassthroughIsOnlyAllowedForMp3Templates(): void
    {
        $this->login($this->createUser());
        $body = $this->json('PATCH', '/api/stream-templates/aac-high', ['passthrough_when_source_matches' => true]);
        $this->assertStatus(422);
        self::assertStringContainsString('nur bei MP3', $body['error']['message']);

        $this->json('PATCH', '/api/stream-templates/mp3', ['passthrough_when_source_matches' => true, 'bitrate' => 192]);
        $this->assertStatus(200);
    }

    /** Liquidsoap beendet sich bei einer Bitrate, die es bei MP3 nicht gibt, samt allen Streams des Senders. */
    public function testMp3TemplatesOnlyTakeBitratesOfTheFormat(): void
    {
        $this->login($this->createUser());
        $body = $this->json('PATCH', '/api/stream-templates/mp3', ['bitrate' => 100]);
        $this->assertStatus(422);
        self::assertSame('MP3 mit 44100 Hz gibt es mit 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256 und 320 kbps. Wähle einen dieser Werte.', $body['error']['message']);
        self::assertArrayHasKey('bitrate', $body['error']['fields']);

        // 144 kbps gibt es nur bei den niedrigen Abtastraten, 320 kbps nur bei den hohen.
        $this->json('PATCH', '/api/stream-templates/mp3', ['bitrate' => 144]);
        $this->assertStatus(422);
        $this->json('PATCH', '/api/stream-templates/mp3', ['bitrate' => 144, 'samplerate' => 22050]);
        $this->assertStatus(200);
        $this->json('PATCH', '/api/stream-templates/mp3', ['bitrate' => 320]);
        $this->assertStatus(422);
        // Wer nur die Abtastrate ändert, bekommt dieselbe Prüfung.
        $this->json('PATCH', '/api/stream-templates/mp3', ['samplerate' => 48000]);
        $this->assertStatus(422);
        $this->json('PATCH', '/api/stream-templates/mp3', ['samplerate' => 48000, 'bitrate' => 320]);
        $this->assertStatus(200);

        // Ein anderer Codec bringt seine alte Bitrate mit; AAC selbst nimmt jeden Wert.
        $this->json('PATCH', '/api/stream-templates/aac-high', ['bitrate' => 100]);
        $this->assertStatus(200);
        $this->json('PATCH', '/api/stream-templates/aac-high', ['codec' => 'mp3']);
        $this->assertStatus(422);

        $bitrates = $this->json('GET', '/api/stream-templates')['mp3_bitrates'];
        self::assertSame(320, max($bitrates['44100']));
        self::assertSame(160, max($bitrates['22050']));
        self::assertNotContains(8, $bitrates['22050']);
    }

    public function testMismatchDisablesPassthrough(): void
    {
        $station = $this->createStation();
        $station->recordDetectedFormat('AAC 128 kbps', true);
        $this->em()->flush();
        self::assertFalse($station->stream('mp3')?->isPassthrough());
    }

    public function testSoundProcessingEndsPassthrough(): void
    {
        $station = $this->createStation();
        $station->declareSourceFormat('mp3', 128);
        $stream = $station->stream('mp3');
        self::assertNotNull($stream);
        self::assertTrue($stream->isPassthrough());
        self::assertSame(128, $stream->effectiveBitrate());

        $station->setSoundEnabled(true);
        self::assertFalse($stream->isPassthrough());
        self::assertTrue($stream->canPassThrough());
        self::assertSame($stream->template()->bitrate(), $stream->effectiveBitrate());
    }

    public function testStreamUrlsFollowDistributionChannelsSetting(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->service(SettingsRegistry::class)->set('distribution.channels', ['web=Website', 'alexa=Alexa'], null);
        $streams = $this->json('GET', '/api/stations/visador/streams')['streams'];
        self::assertSame(['web', 'alexa'], array_column($streams[0]['urls'], 'channel'));
        self::assertSame('Website', $streams[0]['urls'][0]['label']);
    }

    public function testTeamMemberCannotChangeStation(): void
    {
        $this->createUser();
        $team = $this->createUser('team@example.org', false);
        $this->addMember($team, $this->createStation(), Membership::ROLE_STATION_TEAM);
        $this->login($team);
        $this->json('GET', '/api/stations/visador');
        $this->assertStatus(200);
        $body = $this->json('PATCH', '/api/stations/visador', ['name' => 'Anders']);
        $this->assertStatus(403);
        self::assertStringContainsString('Sender-Admin', $body['error']['message']);
        $this->json('GET', '/api/stations/visador/connection');
        $this->assertStatus(403);
    }

    public function testStationAdminSeesOnlyOwnStations(): void
    {
        $this->createUser();
        $admin = $this->createUser('admin@example.org', false);
        $this->addMember($admin, $this->createStation(), Membership::ROLE_STATION_ADMIN);
        $this->createStation('luebeck', 'Radio Lübeck');
        $this->login($admin);
        self::assertSame(['visador'], array_column($this->json('GET', '/api/stations')['stations'], 'slug'));
        $this->json('GET', '/api/stations/luebeck');
        $this->assertStatus(404);
    }

    public function testConnectionShowsPasswordAndRegenerates(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $connection = $this->json('GET', '/api/stations/visador/connection');
        self::assertSame('ingest.radio.localhost', $connection['host']);
        self::assertSame(8100, $connection['port']);
        self::assertSame(8101, $connection['shoutcast_port']);
        self::assertSame(['host' => 'visador.in.radio.localhost', 'port' => 443, 'tls' => true], $connection['ingest']);
        // Ohne Erlaubnis des Senders bleibt die Adresse ohne TLS weg; der Schalter ist verfügbar (Issue 57).
        self::assertNull($connection['ingest_legacy']);
        self::assertTrue($connection['ingest_plain_available']);
        self::assertFalse($connection['ingest_plain_allowed']);
        $this->json('PATCH', '/api/stations/visador', ['ingest_plain_allowed' => true]);
        $this->assertStatus(200);
        $connection = $this->json('GET', '/api/stations/visador/connection');
        self::assertTrue($connection['ingest_plain_allowed']);
        self::assertSame(['host' => 'visador.in-legacy.radio.localhost', 'port' => 8010, 'tls' => false], $connection['ingest_legacy']);
        // Ab Werk sind die Ports der Sendeprogramme nicht direkt offen.
        self::assertNull($connection['direct']);
        self::assertSame(32, \strlen($connection['password']));
        $new = $this->json('POST', '/api/stations/visador/source-password');
        self::assertNotSame($connection['password'], $new['password']);
        self::assertSame($new['password'], $this->json('GET', '/api/stations/visador/connection')['password']);
    }

    public function testPullSourceNeedsUrl(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $body = $this->json('PATCH', '/api/stations/visador', ['source_mode' => 'pull']);
        $this->assertStatus(422);
        self::assertStringContainsString('http://', $body['error']['message']);
        $this->json('PATCH', '/api/stations/visador', ['source_mode' => 'pull', 'pull_url' => 'https://example.org/stream.mp3']);
        $this->assertStatus(200);
    }

    public function testStationChangesAreAudited(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->json('PATCH', '/api/stations/visador', ['name' => 'Visador']);
        $event = $this->em()->getRepository(AuditEvent::class)->findOneBy(['action' => 'station.updated']);
        self::assertSame(['fields' => ['name']], $event?->data());
    }

    public function testStationAdminRemovesMemberButNotLastAdmin(): void
    {
        $this->createUser();
        $station = $this->createStation();
        $admin = $this->createUser('admin@example.org', false);
        $team = $this->createUser('team@example.org', false);
        $this->addMember($admin, $station, Membership::ROLE_STATION_ADMIN);
        $this->addMember($team, $station, Membership::ROLE_STATION_TEAM);
        $this->login($admin);

        $members = $this->json('GET', '/api/stations/visador/members')['members'];
        self::assertCount(2, $members);
        $body = $this->json('PATCH', '/api/stations/visador/members/'.$admin->id()->toRfc4122(), ['role' => 'station_team']);
        $this->assertStatus(409);
        self::assertStringContainsString('letzte Sender-Admin', $body['error']['message']);
        $this->json('DELETE', '/api/stations/visador/members/'.$team->id()->toRfc4122());
        $this->assertStatus(204);
        self::assertCount(1, $this->json('GET', '/api/stations/visador/members')['members']);
    }
}
