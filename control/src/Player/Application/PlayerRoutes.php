<?php

declare(strict_types=1);

namespace App\Player\Application;

/**
 * Pfade des Players als Traefik-Regeln. Dieselben Regeln stehen in deploy/origin/traefik/dynamic.yml (Router
 * out-player und out-feed); PlayerRoutesTest hält beide gleich.
 */
final class PlayerRoutes
{
    /** Player-Datei, Einstellungen und Popup: beantwortet control. */
    public const TRAEFIK_PATHS = '(Path(`/player.js`) || PathRegexp(`^/player-[0-9a-z.]+\.js$`) || PathPrefix(`/player/`))';

    /** Titel und Pegel: beantwortet der Verteiler aus seinem Kurzzeitspeicher und fragt control einmal je Frist. */
    public const TRAEFIK_FEED_PATHS = 'PathPrefix(`/now-playing`)';

    /** Vorrang der Regeln vor der allgemeinen Regel der Adresse; Titel und Pegel stehen über den Player-Pfaden. */
    public const TRAEFIK_PRIORITY = 100;
    public const TRAEFIK_FEED_PRIORITY = 110;
}
