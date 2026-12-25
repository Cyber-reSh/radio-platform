<?php

declare(strict_types=1);

namespace App\Tests\Player;

use App\Delivery\Domain\CustomHost;
use App\Player\Application\PlayerOptions;
use App\Player\Domain\PlayerWidget;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Tests\Support\ApiTestCase;

final class PlayerOptionsTest extends ApiTestCase
{
    public function testDefaultsAreComplete(): void
    {
        $station = $this->createStation();
        $options = $this->service(PlayerOptions::class)->normalize($station, ['stream' => 'mp3']);
        self::assertSame([
            'style' => 'glass', 'form' => 'capsule', 'corner' => 'bottom-right', 'offset' => 16, 'theme' => 'auto',
            'accent' => '#ff375f', 'background' => null, 'logo' => true, 'cover' => true, 'meter' => 'level',
            'history' => true, 'history_length' => 5, 'listeners' => false, 'volume' => 80, 'stream' => 'mp3',
            'fallback_stream' => null, 'button_text' => 'Live hören', 'host' => null, 'show' => true, 'hls' => false,
        ], $options);
    }

    /** Issue 180: Player von früher kennen die Option nicht. Sie zeigen die Sendung, bis der Sender sie abschaltet. */
    public function testPlayerFromBeforeShowsTheProgramme(): void
    {
        $station = $this->createStation();
        $player = new PlayerWidget($station, 'Alt', 'alt', ['stream' => 'mp3', 'style' => 'console'], new \DateTimeImmutable());
        self::assertTrue($player->options()['show']);
        self::assertTrue($player->toArray()['options']['show']);
        $off = $this->service(PlayerOptions::class)->normalize($station, ['show' => false], $player->options());
        self::assertFalse($off['show']);
        $player->update('Alt', 'alt', $off, true, new \DateTimeImmutable());
        self::assertFalse($player->options()['show']);

        $this->expectExceptionMessage('„Sendung anzeigen“ muss an oder aus sein (true oder false).');
        $this->service(PlayerOptions::class)->normalize($station, ['stream' => 'mp3', 'show' => 'ja']);
    }

    public function testHlsNeedsHlsAtTheStation(): void
    {
        $station = $this->createStation();
        $options = $this->service(PlayerOptions::class);
        try {
            $options->normalize($station, ['stream' => 'mp3', 'hls' => true]);
            self::fail('HLS wurde ohne HLS am Sender angenommen.');
        } catch (ApiException $e) {
            self::assertSame('HLS ist bei diesem Sender ausgeschaltet. Schalte es unter „Allgemein“ ein, dann kann der Player damit beginnen.', $e->getMessage());
        }
        $station->setHlsEnabled(true);
        $saved = $options->normalize($station, ['stream' => 'mp3', 'hls' => true]);
        self::assertTrue($saved['hls']);

        // Schaltet der Sender HLS später aus, bleibt der Player bearbeitbar; die Wahl bleibt gespeichert.
        $station->setHlsEnabled(false);
        self::assertTrue($options->normalize($station, ['volume' => 50], $saved)['hls']);
        self::assertFalse($options->normalize($station, ['hls' => false], $saved)['hls']);

        $this->expectExceptionMessage('„HLS zuerst“ muss an oder aus sein (true oder false).');
        $options->normalize($station, ['stream' => 'mp3', 'hls' => 1]);
    }

    public function testHostMustBeAReadyDomainOfTheStation(): void
    {
        $station = $this->createStation();
        $host = new CustomHost($station, 'listen.visador.example');
        $this->em()->persist($host);
        $this->em()->flush();
        $options = $this->service(PlayerOptions::class);
        try {
            $options->normalize($station, ['stream' => 'mp3', 'host' => 'listen.visador.example']);
            self::fail('Eine Domain ohne bestandene Prüfung darf der Player nicht nutzen.');
        } catch (ApiException $e) {
            self::assertSame('Die Domain listen.visador.example ist bei diesem Sender noch nicht bereit. Warte, bis DNS und Zertifikat unter Adressen geprüft sind, oder nimm die Hörer-Adresse.', $e->details['fields']['host']);
        }
        $host->recordDnsCheck(true, 'ok', new \DateTimeImmutable());
        $host->recordTlsCheck(true, 'ok');
        $host->recordOwnershipCheck(true, 'ok');
        $this->em()->flush();
        self::assertSame('listen.visador.example', $options->normalize($station, ['stream' => 'mp3', 'host' => 'listen.visador.example'])['host']);
    }

    public function testRejectsUnknownStyle(): void
    {
        $station = $this->createStation();
        try {
            $this->service(PlayerOptions::class)->normalize($station, ['stream' => 'mp3', 'style' => 'neon']);
            self::fail('neon darf kein Stil sein');
        } catch (ApiException $e) {
            self::assertSame(422, $e->status);
            self::assertStringContainsString('glass, console oder station', $e->getMessage());
            self::assertArrayHasKey('style', $e->details['fields']);
        }
    }

    public function testHistoryLengthRespectsSetting(): void
    {
        $user = $this->createUser();
        $station = $this->createStation();
        $this->service(SettingsRegistry::class)->set('player.history_max', 3, $user);
        $options = $this->service(PlayerOptions::class);
        self::assertSame(3, $options->normalize($station, ['stream' => 'mp3', 'history_length' => 3])['history_length']);
        $this->expectException(ApiException::class);
        $options->normalize($station, ['stream' => 'mp3', 'history_length' => 4]);
    }

    public function testAccentMustBeHex(): void
    {
        $station = $this->createStation();
        $options = $this->service(PlayerOptions::class);
        self::assertSame('#1f9fd6', $options->normalize($station, ['stream' => 'mp3', 'accent' => '#1F9FD6'])['accent']);
        $this->expectException(ApiException::class);
        $options->normalize($station, ['stream' => 'mp3', 'accent' => '#12345']);
    }

    public function testMergesWithCurrentOptions(): void
    {
        $station = $this->createStation();
        $options = $this->service(PlayerOptions::class);
        $current = $options->normalize($station, ['stream' => 'mp3', 'style' => 'console']);
        $merged = $options->normalize($station, ['cover' => false], $current);
        self::assertSame('console', $merged['style']);
        self::assertFalse($merged['cover']);
    }

    public function testUnknownKeyIsRejected(): void
    {
        $station = $this->createStation();
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('„farbe“');
        $this->service(PlayerOptions::class)->normalize($station, ['stream' => 'mp3', 'farbe' => 'rot']);
    }
}
