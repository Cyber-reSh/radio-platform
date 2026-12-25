<?php

declare(strict_types=1);

namespace App\Edges\Application;

/**
 * Was ein Edge-Server zum Start von control bekommt: Adressen, Abbilder, weitere Einstellungen, das Zertifikat seiner
 * Domain und das Paket mit seinen Dateien. Die Werte kommen aus der Umgebung von control und werden hier geprüft.
 */
final readonly class EdgeDeployment
{
    /** Diese Werte setzt der Start des Servers selbst; EDGE_ENV darf sie nicht ersetzen. */
    private const RESERVED = ['CONTROL_URL', 'EDGE_TOKEN', 'RELAY_PASSWORD', 'RELAY_AUTH', 'EDGE_HOSTNAME', 'EDGE_FQDN', 'NODE_GROUP', 'NSS_TOKEN', 'ORIGIN_URL', 'ICECAST_IMAGE', 'NSS_IMAGE', 'HLS_SIGNING_KEY'];
    /** Kürzester Schlüssel für die Links von HLS; dieselbe Grenze wie beim Verteiler und in deploy.sh. */
    private const HLS_SIGNING_KEY_MIN = 32;
    private const IMAGES = ['ICECAST_IMAGE' => 'radio-platform-icecast', 'NSS_IMAGE' => 'radio-platform-nss'];

    public string $controlUrl;
    private string $originUrl;
    private string $imageRegistry;
    /** @var array<string, string> eigenes Abbild je Name; leer heißt: aus Ablage und Version */
    private array $images;
    /** @var list<string> */
    private array $extra;
    /** Schlüssel, mit dem der Verteiler HLS-Links signiert; leer heißt: HLS ist auf den Edge-Servern aus. */
    private string $hlsSigningKey;

    public function __construct(
        string $controlUrl,
        string $originUrl,
        string $imageRegistry,
        string $icecastImage,
        string $nssImage,
        string $extraEnv,
        private string $certificateFile,
        private string $bundleFile,
        private string $projectDir,
        string $hlsSigningKey = '',
    ) {
        $hlsSigningKey = trim($hlsSigningKey);
        if ($hlsSigningKey !== '' && preg_match('~^[A-Za-z0-9._-]{'.self::HLS_SIGNING_KEY_MIN.',}$~', $hlsSigningKey) !== 1) {
            throw new \InvalidArgumentException(\sprintf('HLS_SIGNING_KEY muss mindestens %d Zeichen aus Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich haben. deploy.sh erzeugt den Schlüssel, wenn die Zeile in .env leer ist.', self::HLS_SIGNING_KEY_MIN));
        }
        $this->hlsSigningKey = $hlsSigningKey;
        $this->controlUrl = self::url('EDGE_CONTROL_URL', $controlUrl, 'die Adresse, unter der Edge-Server control erreichen, etwa https://app.radio.example');
        $this->originUrl = self::url('ORIGIN_PUBLIC_URL', $originUrl, 'die Adresse des Origin, etwa https://origin.radio.example');
        $imageRegistry = trim($imageRegistry);
        if (preg_match('~^[a-z0-9]([a-z0-9._-]*[a-z0-9])?(:\d{1,5})?(/[a-z0-9]([a-z0-9._-]*[a-z0-9])?)*$~', $imageRegistry) !== 1) {
            throw new \InvalidArgumentException(\sprintf('EDGE_IMAGE_REGISTRY „%s“ ist ungültig. Erwartet wird die Ablage der Abbilder in Kleinbuchstaben, etwa ghcr.io/beispiel.', $imageRegistry));
        }
        $this->imageRegistry = $imageRegistry;
        $images = [];
        foreach (['ICECAST_IMAGE' => $icecastImage, 'NSS_IMAGE' => $nssImage] as $name => $image) {
            $image = trim($image);
            if ($image !== '' && preg_match('~^[a-z0-9]([a-z0-9._-]*[a-z0-9])?(:\d{1,5})?(/[a-z0-9]([a-z0-9._-]*[a-z0-9])?)*(:[A-Za-z0-9_][A-Za-z0-9._-]{0,127})?(@sha256:[0-9a-f]{64})?$~', $image) !== 1) {
                throw new \InvalidArgumentException(\sprintf('EDGE_%s „%s“ ist kein Abbild. Erwartet wird eine Angabe wie ghcr.io/beispiel/radio-platform-icecast:1.2.3 oder mit Digest (@sha256:…); leer nimmt das Abbild dieser Version aus EDGE_IMAGE_REGISTRY.', $name, $image));
            }
            $images[$name] = $image;
        }
        $this->images = $images;
        $extra = [];
        foreach (array_filter(array_map(trim(...), explode(',', $extraEnv)), static fn (string $entry): bool => $entry !== '') as $entry) {
            if (preg_match('~^([A-Z][A-Z0-9_]{0,63})=([^\s,]{0,500})$~', $entry, $m) !== 1) {
                throw new \InvalidArgumentException(\sprintf('EDGE_ENV enthält den Eintrag „%s“, der sich nicht lesen lässt. Erwartet werden Einträge der Form NAME=wert, durch Komma getrennt, etwa ICECAST_MAX_CLIENTS=8000,RELAY_UPDATE_SECONDS=30.', $entry));
            }
            if (\in_array($m[1], self::RESERVED, true)) {
                throw new \InvalidArgumentException(\sprintf('EDGE_ENV darf %s nicht setzen: Diesen Wert vergibt die Plattform je Edge-Server selbst. Entferne den Eintrag.', $m[1]));
            }
            $extra[] = $entry;
        }
        $this->extra = $extra;
    }

    /** Ob die Edge-Server einen Stream erst mit dem ersten Hörer abholen (RELAY_ON_DEMAND=1 in EDGE_ENV). */
    public function relayOnDemand(): bool
    {
        return \in_array('RELAY_ON_DEMAND=1', $this->extra, true);
    }

    private static function url(string $name, string $value, string $hint): string
    {
        $value = rtrim(trim($value), '/');
        if (preg_match('~^https?://[^\s/?#]+(/[^\s?#]*)?$~', $value) !== 1) {
            throw new \InvalidArgumentException(\sprintf('%s „%s“ ist ungültig. Erwartet wird %s.', $name, $value, $hint));
        }

        return $value;
    }

    /**
     * Zeilen für die Umgebung des Edge-Servers (NAME=wert): Origin, Abbilder in der Version dieser Plattform (oder die
     * eigenen aus EDGE_ICECAST_IMAGE und EDGE_NSS_IMAGE), der Schlüssel für die Links von HLS und die Einträge aus EDGE_ENV.
     *
     * @return list<string>
     */
    public function configLines(): array
    {
        $lines = ['ORIGIN_URL='.$this->originUrl];
        foreach (self::IMAGES as $name => $image) {
            $lines[] = $name.'='.($this->images[$name] !== '' ? $this->images[$name] : \sprintf('%s/%s:%s', $this->imageRegistry, $image, $this->version()));
        }

        if ($this->hlsSigningKey !== '') {
            $lines[] = 'HLS_SIGNING_KEY='.$this->hlsSigningKey;
        }

        return [...$lines, ...$this->extra];
    }

    private function version(): string
    {
        $file = $this->projectDir.'/VERSION';
        $version = is_file($file) ? trim((string) file_get_contents($file)) : '';

        return preg_match('~^[0-9A-Za-z][0-9A-Za-z._-]{0,63}$~', $version) === 1 ? $version : 'dev';
    }

    /** Pfad des Pakets mit den Dateien des Edge-Servers; null, wenn es fehlt. */
    public function bundle(): ?string
    {
        return is_file($this->bundleFile) && is_readable($this->bundleFile) ? $this->bundleFile : null;
    }

    public function bundleMissingMessage(): string
    {
        return \sprintf('Das Paket mit den Dateien des Edge-Servers fehlt unter %s (EDGE_BUNDLE_FILE). Es gehört zum Abbild von control; prüfe die Einstellung oder spiele die Version neu ein.', $this->bundleFile);
    }

    /**
     * Zertifikat samt Schlüssel der Edge-Domain als PEM, wie der Dienst edge-certificate es ablegt.
     *
     * @return array{pem: ?string, not_after: ?\DateTimeImmutable, code: ?string, message: ?string}
     */
    public function certificate(): array
    {
        if (!is_file($this->certificateFile) || !is_readable($this->certificateFile)) {
            return ['pem' => null, 'not_after' => null, 'code' => 'certificate_missing', 'message' => \sprintf(
                'Das Zertifikat der Edge-Server liegt noch nicht unter %s. Der Dienst edge-certificate legt es ab, sobald Traefik es für die Domain aus EDGE_DOMAIN geholt hat; prüfe EDGE_DOMAIN in der .env des Origin und „docker compose logs edge-certificate“.',
                $this->certificateFile,
            )];
        }
        $pem = (string) file_get_contents($this->certificateFile);
        $parsed = str_contains($pem, 'PRIVATE KEY-----') ? @openssl_x509_parse($pem) : false;
        if ($parsed === false || !isset($parsed['validTo_time_t']) || @openssl_pkey_get_private($pem) === false) {
            return ['pem' => null, 'not_after' => null, 'code' => 'certificate_unreadable', 'message' => \sprintf(
                'Die Datei %s enthält kein lesbares Zertifikat mit Schlüssel. Lösche sie und starte den Dienst edge-certificate neu; er legt sie frisch an.',
                $this->certificateFile,
            )];
        }

        return ['pem' => $pem, 'not_after' => (new \DateTimeImmutable('@'.(int) $parsed['validTo_time_t']))->setTimezone(new \DateTimeZone('UTC')), 'code' => null, 'message' => null];
    }
}
