<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use App\Shared\Application\PlatformConfig;

/**
 * Adresse, an die Passkeys gebunden sind. Ein Gerät gibt einen Passkey nur auf der Seite heraus, für die er angelegt
 * wurde; ändert sich der Name in PASSKEY_ORIGIN oder APP_HOST, brauchen alle Konten neue Passkeys.
 */
final readonly class RelyingParty
{
    /** Name, für den die Passkeys gelten, etwa app.example.org. */
    public string $id;
    /** Volle Herkunft der Oberfläche, etwa https://app.example.org. */
    public string $origin;

    /** @param string $configuredOrigin PASSKEY_ORIGIN; leer heißt https://<APP_HOST> */
    public function __construct(PlatformConfig $platform, string $configuredOrigin)
    {
        $origin = mb_strtolower(rtrim(trim($configuredOrigin), '/'));
        if ($origin === '') {
            $origin = 'https://'.mb_strtolower($platform->appHost);
        }
        $parts = parse_url($origin);
        if (preg_match('~^https?://[^/\s?#@]+$~', $origin) !== 1 || !\is_array($parts) || !isset($parts['host'])) {
            throw new \InvalidArgumentException(sprintf('PASSKEY_ORIGIN muss die Adresse der Oberfläche mit https:// und ohne Pfad sein, etwa https://app.example.org; eingetragen ist „%s“. Leer gilt https://<APP_HOST>.', $configuredOrigin));
        }
        $this->origin = $origin;
        $this->id = $parts['host'];
    }
}
