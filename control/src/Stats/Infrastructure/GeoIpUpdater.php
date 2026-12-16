<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use MaxMind\Db\Reader;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Lädt die GeoIP-Datenbanken (DB-IP Lite City und ASN) des aktuellen Monats, prüft sie mit einer Probeabfrage und
 * tauscht sie atomar. Ist eine Datei für den Monat schon da, bleibt sie.
 */
final readonly class GeoIpUpdater
{
    public function __construct(
        private HttpClientInterface $http,
        private ClockInterface $clock,
        private string $directory,
        private string $cityFile,
        private string $asnFile,
        private string $cityUrl,
        private string $asnUrl,
    ) {
    }

    /**
     * @return array<string, string> Datei => Ergebnis in Worten
     *
     * @throws GeoIpUpdateFailed
     */
    public function update(bool $force = false): array
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new GeoIpUpdateFailed(\sprintf('Das Verzeichnis %s lässt sich nicht anlegen. Prüfe GEOIP_DIR und die Rechte.', $this->directory));
        }
        $month = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m');
        $results = [];
        foreach ([$this->cityFile => $this->cityUrl, $this->asnFile => $this->asnUrl] as $file => $url) {
            $results[$file] = $this->fetch($file, str_replace('{month}', $month, $url), $month, $force);
        }

        return $results;
    }

    private function fetch(string $file, string $url, string $month, bool $force): string
    {
        $target = rtrim($this->directory, '/').'/'.$file;
        $marker = $target.'.month';
        if (!$force && is_file($target) && @file_get_contents($marker) === $month) {
            return \sprintf('schon auf dem Stand %s', $month);
        }
        try {
            $response = $this->http->request('GET', $url, ['timeout' => 60]);
            $status = $response->getStatusCode();
            if ($status !== 200) {
                throw new GeoIpUpdateFailed(\sprintf('%s antwortet mit %d. DB-IP stellt die Datei des Monats oft erst am 1. bereit; der Worker versucht es täglich erneut.', $url, $status));
            }
            $body = $response->getContent();
        } catch (GeoIpUpdateFailed $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new GeoIpUpdateFailed(\sprintf('%s ist nicht erreichbar: %s. Prüfe die Verbindung des Servers nach außen.', $url, $e->getMessage()));
        }
        $data = str_ends_with(strtolower((string) parse_url($url, \PHP_URL_PATH)), '.gz') ? @gzdecode($body) : $body;
        if (!\is_string($data) || $data === '') {
            throw new GeoIpUpdateFailed(\sprintf('Die Datei von %s ist kein gültiges gzip. Die bisherige Datenbank bleibt in Betrieb.', $url));
        }
        $temporary = $target.'.download';
        file_put_contents($temporary, $data);
        try {
            $reader = new Reader($temporary);
            $reader->get('8.8.8.8');
            $reader->close();
        } catch (\Throwable) {
            @unlink($temporary);
            throw new GeoIpUpdateFailed(\sprintf('Die Datei von %s ist keine lesbare mmdb-Datenbank. Die bisherige Datenbank bleibt in Betrieb.', $url));
        }
        if (!rename($temporary, $target)) {
            throw new GeoIpUpdateFailed(\sprintf('%s ließ sich nicht ersetzen. Prüfe die Rechte in %s.', $target, $this->directory));
        }
        file_put_contents($marker, $month);

        return \sprintf('auf %s aktualisiert', $month);
    }
}
