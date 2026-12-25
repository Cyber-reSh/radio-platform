<?php

declare(strict_types=1);

namespace App\Tests\Edges;

use App\Edges\Application\EdgeDeployment;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeConsulKv;

/** Was ein Edge-Server selbst bei control abholt: Liste der Streams, Zertifikat, Dateien und Einstellungen. */
final class EdgeAccessTest extends ApiTestCase
{
    private const EAS = ['Authorization' => 'Bearer dev-eas-token-0123456789'];
    private const GROUP = [
        'name' => 'nord', 'capacity_tx_mbit' => 900, 'capacity_rx_mbit' => 400, 'scale_up_percent' => 65, 'scale_down_percent' => 25,
        'min_active' => 1, 'max_nodes' => 6, 'min_spare' => 0, 'max_spare' => 2, 'server_type' => 'cpx31', 'location' => 'nbg1',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        FakeConsulKv::reset();
        $this->login($this->createUser());
        $this->json('POST', '/api/edges/groups', self::GROUP);
        $this->assertStatus(201);
        foreach ([self::path('EDGE_CERTIFICATE_FILE'), self::path('EDGE_BUNDLE_FILE')] as $file) {
            @unlink($file);
        }
    }

    private static function path(string $name): string
    {
        return str_replace('%kernel.project_dir%', \dirname(__DIR__, 2), (string) $_SERVER[$name]);
    }

    private static function write(string $name, string $content): string
    {
        $file = self::path($name);
        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), 0o777, true);
        }
        file_put_contents($file, $content);

        return $file;
    }

    /** @return array<string, string> */
    private function issue(string $hostname = 'edge-nord-a1b2c3d4'): array
    {
        $body = $this->json('POST', "/api/internal/edges/$hostname/credentials", ['group' => 'nord'], self::EAS);
        $this->assertStatus(201);

        return $body['values'];
    }

    /** @return array<string, string> */
    private static function relay(string $hostname, string $password): array
    {
        return ['Authorization' => 'Basic '.base64_encode($hostname.':'.$password)];
    }

    /** @param array<string, string> $headers */
    private function get(string $uri, array $headers = []): string
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $this->client->request('GET', $uri, [], [], $server);

        return (string) $this->client->getResponse()->getContent();
    }

    /** Ein selbst signiertes Zertifikat samt Schlüssel, wie es der Dienst edge-certificate ablegt. */
    public static function pem(string $domain = '*.edge.radio.localhost', int $days = 30): string
    {
        $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => $domain], $key, ['digest_alg' => 'sha256']);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $certificate = openssl_csr_sign($csr, null, $key, $days, ['digest_alg' => 'sha256']);
        self::assertNotFalse($certificate);
        openssl_x509_export($certificate, $certificatePem);
        openssl_pkey_export($key, $keyPem);

        return $certificatePem.$keyPem;
    }

    public function testStreamlistNamesTheMountsOfEnabledStreams(): void
    {
        $station = $this->createStation('visador');
        $this->createStation('wismar', 'wismar.fm')->setEnabled(false);
        $station->stream('aac-high')?->setEnabled(false);
        $this->em()->flush();
        $values = $this->issue();

        $list = $this->get('/api/edge/streamlist', self::relay('edge-nord-a1b2c3d4', $values['RELAY_PASSWORD']));
        $this->assertStatus(200);
        self::assertStringStartsWith('text/plain', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $mounts = explode("\n", rtrim($list, "\n"));
        self::assertContains('/visador/mp3', $mounts);
        self::assertNotContains('/visador/aac-high', $mounts, 'Ein abgeschalteter Stream wird nicht weitergereicht.');
        self::assertSame([], array_filter($mounts, static fn (string $m): bool => str_starts_with($m, '/wismar/')), 'Ein abgeschalteter Sender fehlt ganz.');
        foreach ($mounts as $mount) {
            self::assertMatchesRegularExpression('~^/[a-z0-9-]+/[a-z0-9-]+$~', $mount);
        }
        self::assertStringEndsWith("\n", $list, 'Icecast liest die Liste zeilenweise.');
    }

    public function testRelayAccessIsOnlyForTheEdgeItself(): void
    {
        $values = $this->issue('edge-nord-a1b2c3d4');
        $other = $this->issue('edge-nord-ffff0000');

        $this->get('/api/edge/relay-auth', self::relay('edge-nord-a1b2c3d4', $values['RELAY_PASSWORD']));
        $this->assertStatus(204);
        $this->get('/api/edge/relay-auth', ['Authorization' => 'Bearer '.$values['EDGE_TOKEN']]);
        $this->assertStatus(204, 'Das Token des Servers gilt ebenso.');

        $body = json_decode($this->get('/api/edge/relay-auth', self::relay('edge-nord-a1b2c3d4', $other['RELAY_PASSWORD'])), true);
        $this->assertStatus(401, 'Das Passwort eines anderen Servers gilt nicht.');
        self::assertSame('invalid_credentials', $body['error']['code']);
        self::assertStringContainsString('Edge-Server', $body['error']['message']);
        self::assertStringContainsString('widerrufen', $body['error']['message']);
        $this->get('/api/edge/relay-auth', self::relay('edge-nord-unbekannt', $values['RELAY_PASSWORD']));
        $this->assertStatus(401);
        $this->get('/api/edge/relay-auth', self::relay('edge-nord-a1b2c3d4', ''));
        $this->assertStatus(401);
        $this->get('/api/edge/relay-auth');
        $this->assertStatus(401, 'Die Anmeldung der Oberfläche gilt hier nicht.');
        $this->get('/api/edge/relay-auth', ['Authorization' => 'Bearer test-ingest-origin-0123456789abcdef01']);
        $this->assertStatus(401, 'Das Token eines festen Knotens ist kein Edge-Server.');
        $this->get('/api/edge/relay-auth', self::EAS);
        $this->assertStatus(401);

        $this->json('DELETE', '/api/internal/edges/edge-nord-a1b2c3d4/credentials', null, self::EAS);
        $this->assertStatus(204);
        $this->get('/api/edge/relay-auth', self::relay('edge-nord-a1b2c3d4', $values['RELAY_PASSWORD']));
        $this->assertStatus(401, 'Nach dem Abbau gelten die Zugangsdaten nicht mehr.');
        $this->get('/api/edge/streamlist', ['Authorization' => 'Bearer '.$values['EDGE_TOKEN']]);
        $this->assertStatus(401);
        $this->get('/api/edge/relay-auth', self::relay('edge-nord-ffff0000', $other['RELAY_PASSWORD']));
        $this->assertStatus(204, 'Der andere Server bleibt angemeldet.');
    }

    public function testCertificateIsServedToEdgesOnly(): void
    {
        $pem = self::pem();
        self::write('EDGE_CERTIFICATE_FILE', $pem);
        $values = $this->issue();

        $served = $this->get('/api/edge/certificate', ['Authorization' => 'Bearer '.$values['EDGE_TOKEN']]);
        $this->assertStatus(200);
        self::assertSame($pem, $served);
        $headers = $this->client->getResponse()->headers;
        self::assertSame('application/x-pem-file', $headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $headers->get('Cache-Control'));

        $this->get('/api/edge/certificate');
        $this->assertStatus(401);
        $this->get('/api/edge/certificate', ['Authorization' => 'Bearer '.str_repeat('0', 64)]);
        $this->assertStatus(401);
    }

    public function testMissingOrBrokenCertificateIsExplained(): void
    {
        $values = $this->issue();
        $edge = ['Authorization' => 'Bearer '.$values['EDGE_TOKEN']];

        $body = json_decode($this->get('/api/edge/certificate', $edge), true);
        $this->assertStatus(503);
        self::assertSame('certificate_missing', $body['error']['code']);
        self::assertStringContainsString('edge-certificate', $body['error']['message']);
        self::assertStringContainsString('EDGE_DOMAIN', $body['error']['message']);

        self::write('EDGE_CERTIFICATE_FILE', "-----BEGIN CERTIFICATE-----\nkaputt\n-----END CERTIFICATE-----\n");
        $body = json_decode($this->get('/api/edge/certificate', $edge), true);
        $this->assertStatus(503);
        self::assertSame('certificate_unreadable', $body['error']['code']);
        self::assertStringContainsString('Schlüssel', $body['error']['message']);
    }

    public function testOverviewShowsTheStateOfTheCertificate(): void
    {
        self::assertSame('missing', $this->json('GET', '/api/edges')['certificate']['state']);

        self::write('EDGE_CERTIFICATE_FILE', self::pem(days: 90));
        $certificate = $this->json('GET', '/api/edges')['certificate'];
        self::assertSame('ok', $certificate['state']);
        self::assertNull($certificate['message']);
        self::assertMatchesRegularExpression('~^\d{4}-\d\d-\d\dT~', $certificate['not_after']);

        // Vorgabe 14 Tage; ein Zertifikat mit 10 Tagen Restlaufzeit wird gemeldet, mit 5 Tagen Frist nicht mehr.
        self::write('EDGE_CERTIFICATE_FILE', self::pem(days: 10));
        $certificate = $this->json('GET', '/api/edges')['certificate'];
        self::assertSame('expiring', $certificate['state']);
        self::assertStringContainsString('läuft', $certificate['message']);
        $this->service(\App\Settings\Application\SettingsRegistry::class)->set('edges.certificate_warn_days', 5, null);
        self::assertSame('ok', $this->json('GET', '/api/edges')['certificate']['state']);
    }

    public function testBundleAndSettingsReachTheEdge(): void
    {
        $bundle = random_bytes(512);
        self::write('EDGE_BUNDLE_FILE', $bundle);
        $values = $this->issue();
        $edge = ['Authorization' => 'Bearer '.$values['EDGE_TOKEN']];

        $this->client->request('GET', '/api/edge/bundle', [], [], ['HTTP_AUTHORIZATION' => $edge['Authorization']]);
        $this->assertStatus(200);
        $response = $this->client->getResponse();
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $response);
        self::assertSame($bundle, file_get_contents($response->getFile()->getPathname()));
        self::assertSame('application/gzip', $response->headers->get('Content-Type'));

        $lines = explode("\n", rtrim($this->get('/api/edge/config', $edge), "\n"));
        $this->assertStatus(200);
        // .env.test setzt andere Werte als die Vorgaben.
        self::assertContains('ORIGIN_URL=https://origin.radio.localhost', $lines);
        self::assertContains('ICECAST_MAX_CLIENTS=7000', $lines);
        self::assertContains('RELAY_UPDATE_SECONDS=45', $lines);
        // Der Schlüssel für die Links von HLS reist mit: Der Edge-Server prüft damit dieselben Links wie der Origin.
        self::assertContains('HLS_SIGNING_KEY=test-hls-signing-key-0123456789abcdef', $lines);
        $images = array_values(array_filter($lines, static fn (string $l): bool => str_contains($l, '_IMAGE=')));
        self::assertCount(2, $images);
        self::assertMatchesRegularExpression('~^ICECAST_IMAGE=registry\.example/funk/radio-platform-icecast:[0-9A-Za-z.-]+$~', $images[0]);
        // Ein eigenes Abbild (EDGE_NSS_IMAGE) ersetzt die Zusammensetzung aus Ablage und Version.
        self::assertSame('NSS_IMAGE=mirror.example/funk/nss:9.9.9', $images[1]);

        $this->get('/api/edge/bundle');
        $this->assertStatus(401);
        $this->get('/api/edge/config');
        $this->assertStatus(401);

        unlink(self::path('EDGE_BUNDLE_FILE'));
        $body = json_decode($this->get('/api/edge/bundle', $edge), true);
        $this->assertStatus(503);
        self::assertSame('bundle_missing', $body['error']['code']);
        self::assertStringContainsString('EDGE_BUNDLE_FILE', $body['error']['message']);
    }

    public function testIssuedValuesTellTheEdgeWhereControlIs(): void
    {
        $values = $this->issue();
        self::assertSame('https://control.edge-test.example', $values['CONTROL_URL']);
        self::assertSame(['CONTROL_URL', 'EDGE_TOKEN', 'RELAY_PASSWORD'], array_keys($values));
    }

    public function testExtraSettingsAreChecked(): void
    {
        $make = static fn (string $extra, string $control = 'https://app.radio.example', string $registry = 'ghcr.io/beispiel', string $icecast = '') => new EdgeDeployment($control, 'https://origin.radio.example', $registry, $icecast, '', $extra, '/nirgends/edge.pem', '/nirgends/bundle.tar.gz', \dirname(__DIR__, 2));

        self::assertSame([], array_values(array_filter($make('')->configLines(), static fn (string $l): bool => str_starts_with($l, 'ICECAST_MAX'))));
        self::assertContains('VECTOR_IMAGE=timberio/vector:0.64.0-alpine', $make(' VECTOR_IMAGE=timberio/vector:0.64.0-alpine , ICECAST_BURST_SIZE=65536 ')->configLines());

        $cases = [
            ['icecast_max=1', 'EDGE_ENV'],
            ['EDGE_TOKEN=abc', 'EDGE_TOKEN'],
            ["A=1\nB=2", 'EDGE_ENV'],
            ['ORIGIN_URL=https://woanders.example', 'ORIGIN_URL'],
        ];
        foreach ($cases as [$extra, $expected]) {
            try {
                $make($extra);
                self::fail("„{$extra}“ darf nicht gelten.");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($expected, $e->getMessage());
            }
        }
        $withKey = static fn (string $key, string $extra = '') => new EdgeDeployment('https://app.radio.example', 'https://origin.radio.example', 'ghcr.io/beispiel', '', '', $extra, '/nirgends/edge.pem', '/nirgends/bundle.tar.gz', \dirname(__DIR__, 2), $key);
        self::assertContains('HLS_SIGNING_KEY=anderer-schluessel_0123456789.abcdef', $withKey(' anderer-schluessel_0123456789.abcdef ')->configLines());
        self::assertSame([], array_values(array_filter($withKey('')->configLines(), static fn (string $l): bool => str_starts_with($l, 'HLS_'))), 'Ohne Schlüssel am Origin bleibt HLS auf den Edge-Servern aus.');
        foreach ([[str_repeat('a', 31), ''], ['schluessel mit leerzeichen 0123456789abcdef', ''], ['', 'HLS_SIGNING_KEY='.str_repeat('b', 40)]] as [$key, $extra]) {
            try {
                $withKey($key, $extra);
                self::fail("Schlüssel „{$key}“ mit EDGE_ENV „{$extra}“ darf nicht gelten.");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('HLS_SIGNING_KEY', $e->getMessage());
                self::assertStringNotContainsString(str_repeat('b', 40), $e->getMessage(), 'Die Meldung zeigt den Schlüssel nicht.');
            }
        }
        $pinned = 'ghcr.io/beispiel/radio-platform-icecast@sha256:'.str_repeat('a', 64);
        self::assertContains('ICECAST_IMAGE='.$pinned, $make('', icecast: $pinned)->configLines());
        self::assertContains('ICECAST_IMAGE=localhost:5000/icecast:test', $make('', icecast: 'localhost:5000/icecast:test')->configLines());
        try {
            $make('', icecast: 'Icecast mit Leerzeichen');
            self::fail('Ein Abbild mit Leerzeichen darf nicht gelten.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('EDGE_ICECAST_IMAGE', $e->getMessage());
        }
        try {
            $make('', 'app.radio.example');
            self::fail('Eine Adresse ohne http:// oder https:// darf nicht gelten.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('EDGE_CONTROL_URL', $e->getMessage());
        }
        try {
            $make('', 'https://app.radio.example', 'ghcr.io/Beispiel mit Leerzeichen');
            self::fail('Eine Registry mit Leerzeichen darf nicht gelten.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('EDGE_IMAGE_REGISTRY', $e->getMessage());
        }
    }
}
