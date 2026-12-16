<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure;

/**
 * Verschlüsselt Zugangsdaten der Sender (Quellpasswörter, Weitergaben) mit libsodium.
 */
final readonly class Crypto
{
    private string $key;

    public function __construct(string $base64Key)
    {
        $key = base64_decode($base64Key, true);
        if ($key === false || \strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException('APP_ENCRYPTION_KEY muss 32 Byte in Base64 sein. Erzeuge ihn mit: php -r \'echo base64_encode(random_bytes(32));\'');
        }
        $this->key = $key;
    }

    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function decrypt(string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || \strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Ein gespeichertes Geheimnis ist beschädigt. Erzeuge es in der Oberfläche neu.');
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key);
        if ($plain === false) {
            throw new \RuntimeException('Ein gespeichertes Geheimnis lässt sich nicht entschlüsseln. Wurde APP_ENCRYPTION_KEY geändert? Dann das Geheimnis in der Oberfläche neu erzeugen.');
        }

        return $plain;
    }

    public static function randomSecret(int $length = 32): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $result = '';
        for ($i = 0; $i < $length; ++$i) {
            $result .= $alphabet[random_int(0, \strlen($alphabet) - 1)];
        }

        return $result;
    }
}
