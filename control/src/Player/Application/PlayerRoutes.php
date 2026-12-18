<?php

declare(strict_types=1);

namespace App\Player\Application;

/**
 * Pfade des Players als Traefik-Regel. Dieselbe Regel steht in deploy/origin/traefik/dynamic.yml (Router out-player);
 * PlayerRoutesTest hält beide gleich.
 */
final class PlayerRoutes
{
    public const TRAEFIK_PATHS = '(Path(`/player.js`) || PathRegexp(`^/player-[0-9a-z.]+\.js$`) || PathPrefix(`/player/`) || PathPrefix(`/now-playing`))';
}
