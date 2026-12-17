<?php

declare(strict_types=1);

namespace App\Stats\Application;

interface GeoLookup
{
    public function lookup(string $ip): GeoResult;
}
