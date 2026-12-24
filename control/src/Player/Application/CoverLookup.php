<?php

declare(strict_types=1);

namespace App\Player\Application;

use App\Player\Domain\CoverArt;
use App\Settings\Application\SettingsRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sucht das Cover zu einem Titel in einer Bilddatenbank (Einstellung player.cover_source) und speichert das Ergebnis.
 * Die Suche hat eine harte Zeitgrenze. „Kein Cover vorhanden“ gilt für player.cover_miss_ttl Tage; nach einer Störung
 * der Bilddatenbank fragt die Plattform schon nach player.cover_retry_seconds erneut.
 */
final readonly class CoverLookup
{
    public const SOURCES = ['off', 'itunes', 'musicbrainz'];

    public function __construct(
        private EntityManagerInterface $em,
        private HttpClientInterface $http,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private CacheItemPoolInterface $cache,
    ) {
    }

    /** Cover aus dem Zwischenspeicher oder frisch gesucht. */
    public function find(?string $artist, ?string $title): ?string
    {
        $source = $this->settings->string('player.cover_source');
        $key = self::key($artist, $title);
        if ($source === 'off' || $key === null) {
            return null;
        }
        $cached = $this->em->find(CoverArt::class, $key);
        $now = $this->clock->now();
        if ($cached instanceof CoverArt && $cached->source() === $source) {
            $missTtl = $this->settings->int('player.cover_miss_ttl') * 86400;
            if ($cached->url() !== null || $now->getTimestamp() - $cached->lookedUpAt()->getTimestamp() < $missTtl) {
                return $cached->url();
            }
        }
        // Die Pause nach einer Störung prüft die Uhr selbst; der Zwischenspeicher räumt den Eintrag nur weg.
        $pause = $this->cache->getItem('cover_retry_'.$source.'_'.$key);
        if ($pause->isHit() && $now->getTimestamp() < (int) $pause->get()) {
            return null;
        }
        try {
            $url = $this->search($source, (string) $artist, (string) $title);
        } catch (ExceptionInterface $e) {
            $retry = $this->settings->int('player.cover_retry_seconds');
            $this->cache->save($pause->set($now->getTimestamp() + $retry)->expiresAfter($retry));
            $this->logger->info('Cover-Suche ohne Ergebnis: {source} antwortete nicht rechtzeitig oder mit Fehler ({reason}). Der Player zeigt das Logo; der nächste Versuch folgt frühestens in {retry} Sekunden.', ['source' => $source, 'reason' => $e->getMessage(), 'retry' => $retry]);

            return null;
        }
        if ($cached instanceof CoverArt) {
            $cached->record($url, $source, $now);
        } else {
            $this->em->persist(new CoverArt($key, $url, $source, $now));
        }
        $this->em->flush();

        return $url;
    }

    /** Nur aus dem Zwischenspeicher, ohne Anfrage nach außen (für den Titelverlauf). */
    public function cached(?string $artist, ?string $title): ?string
    {
        $key = self::key($artist, $title);
        if ($key === null || $this->settings->string('player.cover_source') === 'off') {
            return null;
        }
        $cached = $this->em->find(CoverArt::class, $key);

        return $cached instanceof CoverArt ? $cached->url() : null;
    }

    private static function key(?string $artist, ?string $title): ?string
    {
        $artist = trim((string) $artist);
        $title = trim((string) $title);
        if ($artist === '' || $title === '') {
            return null;
        }

        return sha1(mb_strtolower($artist.'|'.$title));
    }

    /**
     * @return string|null Adresse des Covers; null, wenn die Bilddatenbank keins kennt
     *
     * @throws ExceptionInterface wenn die Bilddatenbank nicht oder mit einem Fehler antwortet
     */
    private function search(string $source, string $artist, string $title): ?string
    {
        $timeout = (float) $this->settings->int('player.cover_timeout');
        $size = $this->settings->int('player.cover_size');
        $options = ['timeout' => $timeout, 'max_duration' => $timeout, 'headers' => ['User-Agent' => 'radio-platform (cover lookup)', 'Accept' => 'application/json']];
        if ($source === 'itunes') {
            $data = $this->http->request('GET', $this->settings->string('player.cover_itunes_url'), $options + ['query' => ['term' => $artist.' '.$title, 'entity' => 'song', 'limit' => 1]])->toArray();
            $art = $data['results'][0]['artworkUrl100'] ?? null;

            return \is_string($art) ? str_replace('100x100', $size.'x'.$size, $art) : null;
        }
        $query = \sprintf('artist:"%s" AND recording:"%s"', addcslashes($artist, '"'), addcslashes($title, '"'));
        $data = $this->http->request('GET', $this->settings->string('player.cover_musicbrainz_url'), $options + ['query' => ['query' => $query, 'fmt' => 'json', 'limit' => 1]])->toArray();
        $release = $data['recordings'][0]['releases'][0]['id'] ?? null;
        if (!\is_string($release) || preg_match('~^[0-9a-f-]{36}$~', $release) !== 1) {
            return null;
        }
        $archiveSize = $size <= 250 ? 250 : ($size <= 500 ? 500 : 1200);

        return rtrim($this->settings->string('player.cover_archive_url'), '/').'/'.$release.'/front-'.$archiveSize;
    }
}
