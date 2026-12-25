<?php

declare(strict_types=1);

namespace App\Tests\Recordings;

use App\Recordings\Application\FrameParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FrameParserTest extends TestCase
{
    /**
     * @param int<1, max> $chunk
     *
     * @return array{int, float, string} Anzahl, Dauer in Sekunden, Daten
     */
    private static function collect(FrameParser $parser, string $data, int $chunk): array
    {
        $count = 0;
        $seconds = 0.0;
        $bytes = '';
        foreach (str_split($data, $chunk) as $piece) {
            foreach ($parser->push($piece) as [$frame, $duration]) {
                ++$count;
                $seconds += $duration;
                $bytes .= $frame;
            }
        }

        return [$count, $seconds, $bytes];
    }

    public function testMp3FramesComeOutWholeWithTheirDuration(): void
    {
        $data = AudioFixture::mp3(101);
        [$count, $seconds, $bytes] = self::collect(new FrameParser('mp3'), $data, 1000);

        // Den letzten Rahmen bestätigt erst der Beginn des nächsten.
        self::assertSame(100, $count);
        self::assertEqualsWithDelta(2.4, $seconds, 0.0001);
        self::assertSame(substr($data, 0, 100 * AudioFixture::MP3_FRAME_BYTES), $bytes);
    }

    public function testAacFramesComeOutWholeWithTheirDuration(): void
    {
        $data = AudioFixture::aac(48);
        [$count, $seconds, $bytes] = self::collect(new FrameParser('aac'), $data, 333);

        self::assertSame(47, $count);
        self::assertEqualsWithDelta(47 * 1024 / 48000, $seconds, 0.0001);
        self::assertSame(substr($data, 0, \strlen($bytes)), $bytes);
    }

    /** Icecast gibt neuen Hörern Ton ab einer beliebigen Stelle: Der Rest des angefangenen Rahmens zählt nicht. */
    public function testStartInTheMiddleOfAFrameIsCutOff(): void
    {
        $data = substr(AudioFixture::mp3(50), 100);
        [$count, , $bytes] = self::collect(new FrameParser('mp3'), $data, 700);

        self::assertSame(48, $count);
        self::assertSame(1, AudioFixture::firstNumber($bytes));
        self::assertStringStartsWith("\xFF\xFB", $bytes);
    }

    /** Ein Sync-Muster im Inhalt eines Rahmens beginnt keinen neuen. */
    public function testSyncPatternInsideTheContentIsIgnored(): void
    {
        $junk = "abc\xFF\xFB\x94\x00def";
        [$count, , $bytes] = self::collect(new FrameParser('mp3'), $junk.AudioFixture::mp3(10), 64);

        self::assertSame(9, $count);
        self::assertSame(0, AudioFixture::firstNumber($bytes));
    }

    public function testDamagedPartIsSkippedAndTheRestGoesOn(): void
    {
        $data = AudioFixture::mp3(10).str_repeat("\x00", 500).AudioFixture::mp3(10, 10);
        [$count, , $bytes] = self::collect(new FrameParser('mp3'), $data, 512);

        self::assertStringNotContainsString("\x00\x00\x00\x00", $bytes);
        self::assertGreaterThanOrEqual(18, $count);
        self::assertSame(18, AudioFixture::lastNumber($bytes));
    }

    /** @return iterable<string, array{string, int, float}> */
    public static function mp3Headers(): iterable
    {
        yield '44,1 kHz, 128 kbit/s' => ["\xFF\xFB\x90\x00", 417, 1152 / 44100];
        yield '44,1 kHz, 128 kbit/s mit Füllbyte' => ["\xFF\xFB\x92\x00", 418, 1152 / 44100];
        yield '32 kHz, 320 kbit/s' => ["\xFF\xFB\xE8\x00", 1440, 1152 / 32000];
        yield 'MPEG-2, 22,05 kHz, 64 kbit/s' => ["\xFF\xF3\x80\x00", 208, 576 / 22050];
        yield 'MPEG-2.5, 8 kHz, 16 kbit/s' => ["\xFF\xE3\x28\x00", 144, 576 / 8000];
    }

    #[DataProvider('mp3Headers')]
    public function testMp3HeadersOfOtherFormats(string $header, int $length, float $duration): void
    {
        $frame = str_pad($header, $length, 'x');
        $frames = iterator_to_array((new FrameParser('mp3'))->push($frame.$frame.$frame), false);

        self::assertCount(2, $frames);
        self::assertSame($length, \strlen($frames[0][0]));
        self::assertEqualsWithDelta($duration, $frames[0][1], 0.000001);
    }

    /** Kommt nie ein Rahmen, bleibt der Puffer klein. */
    public function testForeignDataDoesNotPileUp(): void
    {
        $parser = new FrameParser('mp3');
        for ($i = 0; $i < 100; ++$i) {
            self::assertSame([], iterator_to_array($parser->push(str_repeat('kein Ton ', 1000)), false));
        }
        self::assertLessThan(10000, $parser->pending());
    }
}
