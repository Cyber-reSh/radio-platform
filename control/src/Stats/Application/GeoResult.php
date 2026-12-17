<?php

declare(strict_types=1);

namespace App\Stats\Application;

/** Region und Netzbetreiber einer Adresse; leer, wenn die Datenbank fehlt oder die Adresse nicht kennt. */
final readonly class GeoResult
{
    public function __construct(
        public ?string $country = null,
        public ?string $region = null,
        public ?string $city = null,
        public ?int $asn = null,
    ) {
    }
}
