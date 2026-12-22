<?php

declare(strict_types=1);

namespace App\Tests\Player;

use App\Player\Application\PlayerRoutes;
use PHPUnit\Framework\TestCase;

/** Die Regeln der Player-Pfade stehen zweimal: in TraefikConfig (eigene Domains) und in dynamic.yml (Hörer-Adresse). */
final class PlayerRoutesTest extends TestCase
{
    public function testTraefikFileUsesSameRule(): void
    {
        $file = (string) file_get_contents(\dirname(__DIR__, 3).'/deploy/origin/traefik/dynamic.yml');
        self::assertSame(2, substr_count($file, '&& '.PlayerRoutes::TRAEFIK_PATHS), 'out-player und out-player-http in dynamic.yml');
        self::assertSame(2, substr_count($file, '&& '.PlayerRoutes::TRAEFIK_FEED_PATHS."\n"), 'out-feed und out-feed-http in dynamic.yml');
        self::assertStringNotContainsString('now-playing', PlayerRoutes::TRAEFIK_PATHS, 'Titel und Pegel gehen an den Verteiler');
    }
}
