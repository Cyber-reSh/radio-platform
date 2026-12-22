<?php

declare(strict_types=1);

namespace App\Tests\Reports;

use App\Reports\Application\LogoFile;
use App\Shared\Application\ApiException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Logos: einfaches SVG geht durch, Skripte jeder Schreibweise nicht (Issue 65). */
final class LogoFileTest extends TestCase
{
    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">%s</svg>';

    public function testPlainSvgIsAccepted(): void
    {
        $svg = sprintf(self::SVG, '<rect width="10" height="10" fill="#fed329"/><use href="#a"/>');
        self::assertSame('image/svg+xml', LogoFile::check($svg, 10_000, 2_000));
    }

    /** PNG nur aus Kopf und Ende: Die Maße stehen im IHDR-Block, mehr liest die Prüfung nicht. */
    private static function png(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0)).$chunk('IEND', '');
    }

    /** Ein kleines PNG mit riesigen Maßen sprengt sonst den Speicher beim Bau der Mediadaten (Issue 70). */
    public function testPixelSizeOfPngIsLimitedBySetting(): void
    {
        self::assertSame('image/png', LogoFile::check(self::png(2_000, 1_200), 10_000, 2_000));
        self::assertSame('image/png', LogoFile::check(self::png(3_000, 3_000), 10_000, 4_000), 'Die Grenze kommt aus der Einstellung.');

        foreach ([[2_001, 10], [10, 2_001], [30_000, 30_000]] as [$width, $height]) {
            try {
                LogoFile::check(self::png($width, $height), 10_000, 2_000);
                self::fail(sprintf('%d × %d wurde angenommen.', $width, $height));
            } catch (ApiException $e) {
                self::assertStringContainsString(sprintf('%s × %s Pixel', number_format($width, 0, ',', '.'), number_format($height, 0, ',', '.')), $e->getMessage());
                self::assertStringContainsString('höchstens 2.000 Pixel', $e->getMessage());
                self::assertStringContainsString('reports.logo_max_pixels', $e->getMessage());
            }
        }
    }

    public function testDeclaredSizeOfSvgIsLimitedToo(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="%s" height="%s" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>';
        self::assertSame('image/svg+xml', LogoFile::check(sprintf($svg, '400', '200px'), 10_000, 2_000));
        self::assertSame('image/svg+xml', LogoFile::check(sprintf($svg, '100%', '5em'), 10_000, 2_000), 'Angaben ohne Pixelmaß bleiben erlaubt.');

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('höchstens 2.000 Pixel');
        LogoFile::check(sprintf($svg, '90000', '200'), 10_000, 2_000);
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeParts(): iterable
    {
        yield 'script' => ['<script>alert(1)</script>'];
        yield 'script mit Präfix' => ['<s:script xmlns:s="http://www.w3.org/2000/svg">alert(1)</s:script>'];
        yield 'script mit anderem Präfix' => ['<x:Script xmlns:x="http://www.w3.org/2000/svg">alert(1)</x:Script>'];
        yield 'Ereignis' => ['<rect onload="alert(1)" width="1" height="1"/>'];
        yield 'Ereignis mit Präfix' => ['<rect xmlns:q="http://www.w3.org/2000/svg" q:onclick="alert(1)" width="1" height="1"/>'];
        yield 'Verweis nach außen' => ['<image href="https://fremd.example/x.png"/>'];
        yield 'foreignObject' => ['<foreignObject><p xmlns="http://www.w3.org/1999/xhtml">x</p></foreignObject>'];
        yield 'Animation setzt Verweis' => ['<a><set attributeName="href" to="javascript:alert(1)"/></a>'];
    }

    #[DataProvider('unsafeParts')]
    public function testUnsafeSvgIsRefused(string $part): void
    {
        $this->expectException(ApiException::class);
        LogoFile::check(sprintf(self::SVG, $part), 10_000, 2_000);
    }
}
