<?php

declare(strict_types=1);

namespace App\Tests\Encoder;

use App\Encoder\Application\ScriptRenderer;
use App\Encoder\Application\StandbyPlan;
use App\Settings\Application\SettingsRegistry;
use App\Settings\Application\SettingValidationError;
use App\Stations\Domain\Station;
use App\Stats\Application\AccessLogParser;
use App\Tests\Support\ApiTestCase;

/**
 * Überbrückung bei einem Neustart des Encoders: Der Plan nennt je Stream einen Mount und das Format der Stille.
 */
final class StandbyPlanTest extends ApiTestCase
{
    private const AAC_LC = '%fdkaac(channels=2, samplerate=44100, bitrate=128, aot="mpeg4_aac_lc", afterburner=true, transmux="adts")';
    private const HE_V2 = '%fdkaac(channels=2, samplerate=44100, bitrate=48, aot="mpeg4_he_aac_v2", afterburner=true, transmux="adts")';

    public function testEachEnabledStreamGetsAMountAndTheFormatOfItsEncoder(): void
    {
        $plan = $this->plan([$this->station('visador')]);

        self::assertSame('/_standby', $plan['prefix']);
        self::assertSame(180, $plan['max_hold_seconds']);
        self::assertSame(['/visador/aac-high', '/visador/aac-low', '/visador/mp3'], array_column($plan['mounts'], 'mount'));
        self::assertCount(3, $plan['formats']);

        $formats = array_column($plan['formats'], null, 'key');
        $byMount = [];
        foreach ($plan['mounts'] as $mount) {
            self::assertArrayHasKey($mount['format'], $formats);
            $byMount[$mount['mount']] = $formats[$mount['format']];
        }
        self::assertSame('audio/aac', $byMount['/visador/aac-high']['content_type']);
        self::assertSame('audio/aac', $byMount['/visador/aac-low']['content_type']);
        self::assertSame('audio/mpeg', $byMount['/visador/mp3']['content_type']);
        self::assertStringContainsString("  ".self::AAC_LC.",\n", $byMount['/visador/aac-high']['script']);
        self::assertStringContainsString("  ".self::HE_V2.",\n", $byMount['/visador/aac-low']['script']);
        // Der MP3-Stream reicht die Quelle durch; die Stille hat das Format seines Ersatzprogramms.
        self::assertStringContainsString('  %ffmpeg(format="mp3", %audio(codec="libmp3lame", b="112k", ar=44100, ac=2)),'."\n", $byMount['/visador/mp3']['script']);

        foreach ($plan['formats'] as $format) {
            self::assertSame(ScriptRenderer::hash($format['script']), $format['key']);
            self::assertMatchesRegularExpression('~^[0-9a-f]{64}$~', $format['key']);
            self::assertStringContainsString('environment.get("STANDBY_OUTPUT")', $format['script']);
            self::assertStringContainsString('on_stop=shutdown', $format['script']);
            self::assertStringContainsString('once(blank(duration=10.))', $format['script']);
            self::assertStringNotContainsString('TOKEN', $format['script']);
        }
    }

    public function testEncodedStreamsUseExactlyTheEncoderOfTheStationScript(): void
    {
        $station = $this->station('visador');
        $station->recordDetectedFormat('aac 64 kbps', true);
        $plan = $this->plan([$station]);
        $stationScript = $this->service(ScriptRenderer::class)->render($station);

        self::assertStringNotContainsString('%audio.copy', $stationScript);
        foreach ($plan['formats'] as $format) {
            if (preg_match('~^output\.file\(\n  (.+),\n~m', $format['script'], $match) !== 1) {
                self::fail('Das Skript für die Stille nennt keinen Encoder: '.$format['script']);
            }
            self::assertStringContainsString("  ".$match[1].",\n", $stationScript, 'Die Stille nutzt denselben Encoder wie der Stream.');
        }
        self::assertStringContainsString('%mp3(bitrate=128, samplerate=44100, stereo=true)', implode("\n", array_column($plan['formats'], 'script')));
    }

    public function testStationsWithTheSameStreamsShareTheirFormats(): void
    {
        $plan = $this->plan([$this->station('visador'), $this->station('wismar', 'wismar.fm')]);

        self::assertCount(6, $plan['mounts']);
        self::assertCount(3, $plan['formats']);
        $formats = array_column($plan['mounts'], 'format', 'mount');
        self::assertSame($formats['/visador/aac-low'], $formats['/wismar/aac-low']);
        self::assertNotSame($formats['/visador/aac-low'], $formats['/visador/aac-high']);
    }

    public function testDisabledStreamsAndTheSwitchLeaveMountsOut(): void
    {
        $station = $this->station('visador');
        $station->stream('aac-high')?->setEnabled(false);
        $plan = $this->plan([$station]);
        self::assertSame(['/visador/aac-low', '/visador/mp3'], array_column($plan['mounts'], 'mount'));
        self::assertCount(2, $plan['formats']);

        $this->service(SettingsRegistry::class)->set('encoder.standby_enabled', false, null);
        $plan = $this->plan([$station]);
        self::assertSame([], $plan['mounts']);
        self::assertSame([], $plan['formats']);
        self::assertSame('/_standby', $plan['prefix']);
    }

    public function testSilenceHoldTimeAndPrefixComeFromSettings(): void
    {
        $station = $this->station('visador');
        $default = array_column($this->plan([$station])['formats'], 'key');

        $settings = $this->service(SettingsRegistry::class);
        $settings->set('encoder.standby_silence_seconds', 4, null);
        $settings->set('encoder.standby_max_hold_seconds', 30, null);
        $settings->set('encoder.standby_mount_prefix', '/_pause-1', null);
        $plan = $this->plan([$station]);

        self::assertSame('/_pause-1', $plan['prefix']);
        self::assertSame(30, $plan['max_hold_seconds']);
        foreach ($plan['formats'] as $format) {
            self::assertStringContainsString('once(blank(duration=4.))', $format['script']);
            self::assertNotContains($format['key'], $default, 'Eine andere Länge ist ein anderes Format und erzeugt neue Dateien.');
        }
    }

    public function testSettingsRejectValuesOutsideTheirBounds(): void
    {
        $settings = $this->service(SettingsRegistry::class);
        foreach ([['encoder.standby_silence_seconds', 1], ['encoder.standby_silence_seconds', 61], ['encoder.standby_max_hold_seconds', 4], ['encoder.standby_max_hold_seconds', 86401]] as [$key, $value]) {
            try {
                $settings->set($key, $value, null);
                self::fail(sprintf('%s nimmt %d an.', $key, $value));
            } catch (SettingValidationError $e) {
                self::assertStringContainsString('muss zwischen', $e->getMessage());
            }
        }
        // Ohne den Unterstrich könnte der Pfad auf einen Sender fallen: Kürzel von Sendern beginnen nie damit.
        foreach (['/standby', '_standby', '/_a/b', '/_', '/_Standby', '/_-a', '/_'.str_repeat('a', 31)] as $prefix) {
            try {
                $settings->set('encoder.standby_mount_prefix', $prefix, null);
                self::fail(sprintf('Der Pfad %s wird angenommen.', $prefix));
            } catch (SettingValidationError $e) {
                self::assertSame('„Pfad der Ausweich-Mounts“ hat nicht die erwartete Form. Schrägstrich und Unterstrich, dann Kleinbuchstaben, Ziffern und Bindestriche, etwa /_standby', $e->getMessage());
            }
        }
    }

    public function testInternalApiDeliversThePlanNextToTheScripts(): void
    {
        $this->station('visador');
        $this->station('wismar', 'wismar.fm')->setEnabled(false);
        $this->em()->flush();

        $body = $this->json('GET', '/api/internal/encoder/scripts', null, ['Authorization' => 'Bearer dev-encoder-token']);
        $this->assertStatus(200);
        self::assertCount(1, $body['scripts']);
        self::assertSame('/_standby', $body['standby']['prefix']);
        self::assertSame(180, $body['standby']['max_hold_seconds']);
        self::assertSame(['/visador/aac-high', '/visador/aac-low', '/visador/mp3'], array_column($body['standby']['mounts'], 'mount'), 'Ausgeschaltete Sender bekommen keinen Ausweich.');
        self::assertCount(3, $body['standby']['formats']);
    }

    public function testRequestsOfAStandbyMountAreNoListeners(): void
    {
        $lines = file(__DIR__.'/../Fixtures/stats/traefik-access.log', \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        $line = preg_replace('~"RequestPath":"[^"]*"~', '"RequestPath":"/_standby/visador/mp3"', $lines[0]);
        self::assertIsString($line);
        $parser = $this->service(AccessLogParser::class);
        self::assertNotNull($parser->parse($lines[0]));
        self::assertNull($parser->parse($line));

        // Der Pfad folgt der Einstellung.
        $this->service(SettingsRegistry::class)->set('encoder.standby_mount_prefix', '/_pause', null);
        self::assertNotNull($parser->parse($line));
        self::assertNull($parser->parse(str_replace('/_standby/', '/_pause/', $line)));
    }

    /**
     * @param list<Station> $stations
     *
     * @return array{prefix: string, max_hold_seconds: int, formats: list<array{key: string, script: string, content_type: string}>, mounts: list<array{mount: string, format: string}>}
     */
    private function plan(array $stations): array
    {
        return $this->service(StandbyPlan::class)->payload($stations);
    }

    private function station(string $slug, string $name = 'Visador Radio'): Station
    {
        $station = $this->createStation($slug, $name);
        $station->declareSourceFormat('mp3', 112);
        $this->em()->flush();

        return $station;
    }
}
