<?php

declare(strict_types=1);

namespace App\Tests\Stations;

use App\Encoder\Domain\RelayOutput;
use App\Stations\Domain\StreamTemplate;
use App\Tests\Live\LiveTestCase;

/**
 * Vor dem Speichern einer Vorlage nennt die Oberfläche, welche Sender neu starten und wie viele Hörer gerade verbunden sind.
 */
final class StreamTemplateImpactTest extends LiveTestCase
{
    public function testListsStationsCarryingTheStreamWithTheirListeners(): void
    {
        $this->createStation('wismar', 'wismar.fm');
        $this->createStation('visador');
        $this->createStation('luebeck', 'Radio Lübeck');
        $this->poller([$this->icecastFixture()])->poll();
        $this->login($this->createUser());

        $body = $this->json('GET', '/api/stream-templates/mp3/impact');
        $this->assertStatus(200);
        self::assertSame([
            ['slug' => 'luebeck', 'name' => 'Radio Lübeck', 'listeners' => 0],
            ['slug' => 'visador', 'name' => 'Visador Radio', 'listeners' => 10],
            ['slug' => 'wismar', 'name' => 'wismar.fm', 'listeners' => 11],
        ], $body['stations']);
        self::assertSame(21, $body['listeners']);
        self::assertSame(0, $body['listeners_unknown']);
    }

    public function testSkipsDisabledStreamsAndStationsAndCountsUnknownListeners(): void
    {
        $visador = $this->createStation('visador');
        $wismar = $this->createStation('wismar', 'wismar.fm');
        $this->createStation('luebeck', 'Radio Lübeck');
        $visador->stream('aac-high')?->setEnabled(false);
        $wismar->setEnabled(false);
        $this->em()->flush();
        $this->login($this->createUser());

        $body = $this->json('GET', '/api/stream-templates/aac-high/impact');
        $this->assertStatus(200);
        self::assertSame([['slug' => 'luebeck', 'name' => 'Radio Lübeck', 'listeners' => null]], $body['stations']);
        self::assertSame(0, $body['listeners']);
        self::assertSame(1, $body['listeners_unknown']);
    }

    public function testCountsAStationThatOnlyRelaysTheTemplate(): void
    {
        $visador = $this->createStation('visador');
        $visador->stream('aac-low')?->setEnabled(false);
        /** @var StreamTemplate $template */
        $template = $this->em()->getRepository(StreamTemplate::class)->findOneBy(['slug' => 'aac-low']);
        $this->em()->persist(new RelayOutput($visador, $template, 'icecast', 'relay.example.org', 8000, '/live', 'source', 'verschlüsselt'));
        $this->em()->flush();
        $this->login($this->createUser());

        $body = $this->json('GET', '/api/stream-templates/aac-low/impact');
        self::assertSame(['visador'], array_column($body['stations'], 'slug'));
    }

    public function testIsForOperatorsOnlyAndNamesAnUnknownTemplate(): void
    {
        $this->login($this->createUser('team@example.org', false));
        $this->json('GET', '/api/stream-templates/mp3/impact');
        $this->assertStatus(403);

        $this->login($this->createUser());
        $body = $this->json('GET', '/api/stream-templates/gibtsnicht/impact');
        $this->assertStatus(404);
        self::assertStringContainsString('Das Stream-Format „gibtsnicht“ gibt es nicht.', $body['error']['message']);
    }
}
