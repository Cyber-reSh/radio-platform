<?php

declare(strict_types=1);

namespace App\Tests\Accounts;

use App\Accounts\Application\Totp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Zeitcodes nach RFC 6238, wie sie Authenticator-Apps erzeugen. */
final class TotpTest extends TestCase
{
    private const RFC_SECRET = '12345678901234567890';

    /** @return iterable<string, array{int, string}> Prüfwerte aus Anhang B, auf sechs Stellen gekürzt */
    public static function rfcVectors(): iterable
    {
        yield '1970' => [59, '287082'];
        yield '2005' => [1111111109, '081804'];
        yield '2009' => [1234567890, '005924'];
        yield '2603' => [20000000000, '353130'];
    }

    #[DataProvider('rfcVectors')]
    public function testCodesMatchTheStandard(int $time, string $expected): void
    {
        $secret = Totp::encode(self::RFC_SECRET);
        self::assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        self::assertSame($expected, Totp::code($secret, Totp::step($time)));
    }

    public function testClockDriftIsAcceptedAsFarAsAllowed(): void
    {
        $secret = Totp::newSecret();
        $step = Totp::step(1_800_000_000);
        self::assertSame($step - 1, Totp::match($secret, Totp::code($secret, $step - 1), $step, 1));
        self::assertSame($step + 1, Totp::match($secret, Totp::code($secret, $step + 1), $step, 1));
        self::assertNull(Totp::match($secret, Totp::code($secret, $step - 1), $step, 0));
        self::assertNull(Totp::match($secret, '12345', $step, 1));
    }

    public function testAddressNamesPlatformAndAccount(): void
    {
        self::assertSame(
            'otpauth://totp/Radio%3A%20Nord:betrieb%40example.org?secret=ABC&issuer=Radio%3A%20Nord',
            Totp::uri('Radio: Nord', 'betrieb@example.org', 'ABC'),
        );
    }
}
