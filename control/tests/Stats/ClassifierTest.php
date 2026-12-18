<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Stats\Application\Classifier;
use App\Stats\Application\GeoResult;
use App\Stats\Application\ParsedAccess;
use App\Tests\Support\ApiTestCase;

final class ClassifierTest extends ApiTestCase
{
    private function channel(string $src): string
    {
        $at = new \DateTimeImmutable('2026-12-19 20:00');
        $access = new ParsedAccess('203.0.113.10', $at, $at->modify('+5 minutes'), 'visador.listen.radio.localhost', null, '/mp3', ['src' => $src], 200, 1000, 'Mozilla/5.0', null);
        /** @var Classifier $classifier */
        $classifier = $this->service(Classifier::class);

        return $classifier->classify($access, new GeoResult())->channel;
    }

    public function testClassifierAcceptsPlayerSrc(): void
    {
        $this->login($this->createUser());
        $this->createStation();
        $this->json('POST', '/api/stations/visador/players', ['name' => 'Seitenleiste', 'src' => 'hlsports-seite', 'options' => ['stream' => 'mp3']]);
        $this->assertStatus(201);

        self::assertSame('hlsports-seite', $this->channel('hlsports-seite'));
        self::assertSame('other', $this->channel('unbekannt'), 'Fremdes src zählt als Vorgabe');
    }
}
