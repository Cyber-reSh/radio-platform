<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Passkey-Gerät für Tests: erzeugt echte ES256-Schlüssel und unterschreibt so, wie es ein Browser mit einem Gerät tut.
 * Jede Eigenschaft lässt sich verstellen, um eine fehlerhafte oder gefälschte Antwort zu bauen.
 */
final class SoftwareAuthenticator
{
    public string $origin = 'https://app.radio.localhost';
    public bool $userVerified = true;
    public int $counter = 0;
    /** Rohe Kennung des Passkeys. */
    public string $credentialId;
    public string $userHandle = '';
    private \OpenSSLAsymmetricKey $key;

    public function __construct()
    {
        $this->credentialId = random_bytes(32);
        $this->key = self::newKey();
    }

    /** Wie ein anderes Gerät, das dieselbe Kennung behauptet. */
    public function forgeKey(): void
    {
        $this->key = self::newKey();
    }

    /**
     * @param array<string, mixed> $options Antwort von /api/passkeys/options
     *
     * @return array<string, mixed>
     */
    public function create(array $options): array
    {
        $this->userHandle = self::decode($options['user']['id']);
        $authData = $this->authData($options['rp']['id'], 0x40)
            .str_repeat("\0", 16).pack('n', \strlen($this->credentialId)).$this->credentialId.$this->coseKey();

        return $this->envelope([
            'clientDataJSON' => self::encode($this->clientData('webauthn.create', $options['challenge'])),
            // {"fmt": "none", "attStmt": {}, "authData": h'…'}
            'attestationObject' => self::encode("\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData".self::bytes($authData)),
            'transports' => ['internal'],
        ]);
    }

    /**
     * @param array<string, mixed> $options Antwort von /api/login/passkey/options
     *
     * @return array<string, mixed>
     */
    public function get(array $options): array
    {
        $authData = $this->authData($options['rpId']);
        $clientData = $this->clientData('webauthn.get', $options['challenge']);
        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, \OPENSSL_ALGO_SHA256);

        return $this->envelope([
            'clientDataJSON' => self::encode($clientData),
            'authenticatorData' => self::encode($authData),
            'signature' => self::encode($signature),
            'userHandle' => self::encode($this->userHandle),
        ]);
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    private function envelope(array $response): array
    {
        return ['id' => self::encode($this->credentialId), 'rawId' => self::encode($this->credentialId), 'type' => 'public-key', 'response' => $response, 'clientExtensionResults' => []];
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    private function authData(string $rpId, int $flags = 0): string
    {
        return hash('sha256', $rpId, true).\chr($flags | 0x01 | ($this->userVerified ? 0x04 : 0)).pack('N', $this->counter);
    }

    /** {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y} */
    private function coseKey(): string
    {
        $details = openssl_pkey_get_details($this->key);
        \assert($details !== false);

        return "\xa5\x01\x02\x03\x26\x20\x01\x21".self::bytes(str_pad($details['ec']['x'], 32, "\0", \STR_PAD_LEFT))."\x22".self::bytes(str_pad($details['ec']['y'], 32, "\0", \STR_PAD_LEFT));
    }

    /** Bytefolge in CBOR. */
    private static function bytes(string $data): string
    {
        $length = \strlen($data);

        return ($length < 24 ? \chr(0x40 | $length) : ($length < 256 ? "\x58".\chr($length) : "\x59".pack('n', $length))).$data;
    }

    private static function newKey(): \OpenSSLAsymmetricKey
    {
        // OpenSSL verlangt eine Konfigurationsdatei, die auf manchen Rechnern fehlt; eine leere genügt.
        $config = tempnam(sys_get_temp_dir(), 'openssl');
        \assert($config !== false);
        try {
            $key = openssl_pkey_new(['config' => $config, 'private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        } finally {
            unlink($config);
        }
        if ($key === false) {
            throw new \RuntimeException('OpenSSL konnte keinen Schlüssel erzeugen: '.openssl_error_string());
        }

        return $key;
    }
}
