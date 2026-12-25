<?php

declare(strict_types=1);

namespace App\Tests\Edges;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** bin/export-edge-certificate: zieht das Wildcard-Zertifikat der Edge-Server aus der Ablage von Traefik. */
final class ExportCertificateTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/rp-edge-cert-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    /** @param list<array{string, list<string>, string}> $certificates [Hauptname, weitere Namen, PEM] */
    private function store(array $certificates, string $resolver = 'wildcard'): string
    {
        $entries = [];
        foreach ($certificates as [$main, $sans, $pem]) {
            [$certificate, $key] = self::split($pem);
            $entries[] = ['domain' => ['main' => $main, 'sans' => $sans], 'certificate' => base64_encode($certificate), 'key' => base64_encode($key), 'Store' => 'default'];
        }
        $file = $this->dir.'/acme.json';
        file_put_contents($file, json_encode([$resolver => ['Account' => ['Email' => 'betrieb@example.org'], 'Certificates' => $entries]], \JSON_THROW_ON_ERROR));

        return $file;
    }

    /** @return array{string, string} */
    private static function split(string $pem): array
    {
        $at = strpos($pem, '-----BEGIN PRIVATE KEY-----');
        self::assertNotFalse($at);

        return [substr($pem, 0, $at), substr($pem, $at)];
    }

    /** @param array<string, string> $env */
    private function export(array $env): Process
    {
        $process = new Process([\PHP_BINARY, \dirname(__DIR__, 2).'/bin/export-edge-certificate', '--once'], null, $env + [
            'EDGE_DOMAIN' => 'edge.radio.example',
            'EDGE_CERTIFICATE_SOURCE' => $this->dir.'/acme.json',
            'EDGE_CERTIFICATE_FILE' => $this->dir.'/out/edge.pem',
        ]);
        $process->run();

        return $process;
    }

    public function testWritesTheWildcardOfTheEdgeDomain(): void
    {
        $platform = EdgeAccessTest::pem('*.radio.example');
        $edge = EdgeAccessTest::pem('*.edge.radio.example');
        $this->store([['radio.example', ['*.radio.example'], $platform], ['edge.radio.example', ['*.edge.radio.example'], $edge]]);
        mkdir($this->dir.'/out');

        $process = $this->export([]);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame($edge, file_get_contents($this->dir.'/out/edge.pem'));
        self::assertSame('0400', substr(\sprintf('%o', fileperms($this->dir.'/out/edge.pem')), -4));
        self::assertStringContainsString('*.edge.radio.example', $process->getOutput());
        self::assertSame([], glob($this->dir.'/out/*.tmp*') ?: [], 'Die Zwischendatei bleibt nicht liegen.');

        // Unverändert: Die Datei bleibt, wie sie ist, und der Lauf sagt das.
        $before = filemtime($this->dir.'/out/edge.pem');
        $process = $this->export([]);
        self::assertSame(0, $process->getExitCode());
        self::assertStringContainsString('unverändert', $process->getOutput());
        self::assertSame($before, filemtime($this->dir.'/out/edge.pem'));
        array_map(unlink(...), glob($this->dir.'/out/*') ?: []);
        rmdir($this->dir.'/out');
    }

    public function testOtherDomainAndResolverAreSettings(): void
    {
        $edge = EdgeAccessTest::pem('*.kante.funk.example');
        $this->store([['kante.funk.example', ['*.kante.funk.example'], $edge]], 'dns');

        $process = $this->export(['EDGE_DOMAIN' => 'kante.funk.example', 'EDGE_CERTIFICATE_RESOLVER' => 'dns', 'EDGE_CERTIFICATE_FILE' => $this->dir.'/edge.pem']);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame($edge, file_get_contents($this->dir.'/edge.pem'));
    }

    public function testSaysWhatIsMissing(): void
    {
        $out = ['EDGE_CERTIFICATE_FILE' => $this->dir.'/edge.pem'];
        $process = $this->export($out);
        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('acme.json', $process->getErrorOutput());
        self::assertStringContainsString('Traefik', $process->getErrorOutput());

        $this->store([['radio.example', ['*.radio.example'], EdgeAccessTest::pem('*.radio.example')]]);
        $process = $this->export($out);
        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('*.edge.radio.example', $process->getErrorOutput());
        self::assertStringContainsString('EDGE_DOMAIN', $process->getErrorOutput());
        self::assertFileDoesNotExist($this->dir.'/edge.pem');

        $process = $this->export($out + ['EDGE_CERTIFICATE_RESOLVER' => 'anders']);
        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('„anders“', $process->getErrorOutput());

        $process = $this->export($out + ['EDGE_DOMAIN' => 'Keine Domain']);
        self::assertSame(64, $process->getExitCode());
        self::assertStringContainsString('EDGE_DOMAIN', $process->getErrorOutput());
        $process = $this->export($out + ['EDGE_CERTIFICATE_INTERVAL_SECONDS' => '5']);
        self::assertSame(64, $process->getExitCode());
        self::assertStringContainsString('zwischen 60 und 86400', $process->getErrorOutput());
    }
}
