<?php

declare(strict_types=1);

namespace App\Delivery\Application;

/**
 * Fragt DNS-Einträge ab. Eigene Schnittstelle, damit Tests ohne echtes DNS auskommen.
 *
 * Eine leere Liste heißt: Den Eintrag gibt es nicht. Kommt die Abfrage nicht durch, wirft jede Methode DnsQueryFailed.
 */
interface DnsResolver
{
    /** @return list<string> CNAME-Ziele, kleingeschrieben und ohne Punkt am Ende */
    public function cnames(string $host): array;

    /** @return list<string> IPv4- und IPv6-Adressen, denen der Name am Ende folgt */
    public function addresses(string $host): array;

    /** @return list<string> Werte der TXT-Einträge des Namens */
    public function txt(string $host): array;
}
