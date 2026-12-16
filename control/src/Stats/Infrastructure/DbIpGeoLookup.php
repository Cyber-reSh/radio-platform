<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use App\Stats\Application\GeoLookup;
use App\Stats\Application\GeoResult;
use MaxMind\Db\Reader;
use Psr\Log\LoggerInterface;

/**
 * Region und Netzbetreiber aus den Datenbanken von DB-IP Lite (Format mmdb, Lizenz CC BY 4.0). Fehlt eine Datei, bleibt
 * das Feld leer und die Verarbeitung läuft weiter. Liest eine neue Datei, sobald app:geoip:update sie getauscht hat.
 */
final class DbIpGeoLookup implements GeoLookup
{
    private ?Reader $city = null;
    private ?Reader $asn = null;
    private ?int $cityLoaded = null;
    private ?int $asnLoaded = null;
    private bool $warned = false;

    public function __construct(
        private readonly string $directory,
        private readonly string $cityFile,
        private readonly string $asnFile,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function lookup(string $ip): GeoResult
    {
        $city = $this->read($this->reader('city'), $ip);
        $asn = $this->read($this->reader('asn'), $ip);
        $subdivision = $city['subdivisions'][0]['names']['en'] ?? null;

        return new GeoResult(
            country: \is_string($city['country']['iso_code'] ?? null) ? $city['country']['iso_code'] : null,
            region: \is_string($subdivision) ? mb_substr($subdivision, 0, 100) : null,
            city: \is_string($city['city']['names']['en'] ?? null) ? mb_substr($city['city']['names']['en'], 0, 100) : null,
            asn: \is_int($asn['autonomous_system_number'] ?? null) ? $asn['autonomous_system_number'] : null,
        );
    }

    /** @return array<string, mixed> */
    private function read(?Reader $reader, string $ip): array
    {
        if ($reader === null) {
            return [];
        }
        try {
            $record = $reader->get($ip);
        } catch (\Throwable) {
            return [];
        }

        return \is_array($record) ? $record : [];
    }

    private function reader(string $kind): ?Reader
    {
        $path = rtrim($this->directory, '/').'/'.($kind === 'city' ? $this->cityFile : $this->asnFile);
        clearstatcache(true, $path);
        $mtime = @filemtime($path);
        if ($mtime === false) {
            if (!$this->warned) {
                $this->logger->warning('GeoIP-Datenbank {path} fehlt. Region und Netzbetreiber bleiben leer, bis „php bin/console app:geoip:update“ sie geladen hat.', ['path' => $path]);
                $this->warned = true;
            }

            return null;
        }
        if ($kind === 'city') {
            if ($this->city === null || $this->cityLoaded !== $mtime) {
                $this->city = new Reader($path);
                $this->cityLoaded = $mtime;
            }

            return $this->city;
        }
        if ($this->asn === null || $this->asnLoaded !== $mtime) {
            $this->asn = new Reader($path);
            $this->asnLoaded = $mtime;
        }

        return $this->asn;
    }
}
