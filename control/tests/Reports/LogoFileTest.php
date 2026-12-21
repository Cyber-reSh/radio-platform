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
        self::assertSame('image/svg+xml', LogoFile::check($svg, 10_000));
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
        LogoFile::check(sprintf(self::SVG, $part), 10_000);
    }
}
