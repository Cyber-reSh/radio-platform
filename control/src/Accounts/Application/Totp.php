<?php

declare(strict_types=1);

namespace App\Accounts\Application;

/**
 * Zeitcodes nach RFC 6238. Länge, Schrittweite und Verfahren sind die, die alle Authenticator-Apps ohne weitere Angaben
 * annehmen; andere Werte ignorieren viele Apps stillschweigend.
 */
final class Totp
{
    public const DIGITS = 6;
    private const STEP_SECONDS = 30;
    private const SECRET_BYTES = 20;
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Neuer Schlüssel in Base32, wie ihn Apps erwarten. */
    public static function newSecret(): string
    {
        return self::encode(random_bytes(self::SECRET_BYTES));
    }

    public static function step(int $timestamp): int
    {
        return intdiv($timestamp, self::STEP_SECONDS);
    }

    public static function code(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::decode($secret), true);
        $offset = \ord($hash[-1]) & 0x0F;
        $number = (\ord($hash[$offset]) & 0x7F) << 24 | \ord($hash[$offset + 1]) << 16 | \ord($hash[$offset + 2]) << 8 | \ord($hash[$offset + 3]);

        return str_pad((string) ($number % 10 ** self::DIGITS), self::DIGITS, '0', \STR_PAD_LEFT);
    }

    /** Zeitschritt, zu dem der Code gehört, höchstens $tolerance Schritte neben $step; sonst null. */
    public static function match(string $secret, string $code, int $step, int $tolerance): ?int
    {
        $found = null;
        for ($candidate = $step - $tolerance; $candidate <= $step + $tolerance; ++$candidate) {
            if (hash_equals(self::code($secret, $candidate), $code)) {
                $found = $candidate;
            }
        }

        return $found;
    }

    /** Adresse für den QR-Code; Apps lesen daraus Plattform, Konto und Schlüssel. */
    public static function uri(string $issuer, string $account, string $secret): string
    {
        return sprintf('otpauth://totp/%s:%s?secret=%s&issuer=%s', rawurlencode($issuer), rawurlencode($account), $secret, rawurlencode($issuer));
    }

    public static function encode(string $bytes): string
    {
        $text = '';
        foreach (self::regroup(array_map(ord(...), str_split($bytes)), 8, 5) as $index) {
            $text .= self::BASE32[$index & 31];
        }

        return $text;
    }

    private static function decode(string $base32): string
    {
        $values = array_map(static fn (string $character): int => (int) strpos(self::BASE32, $character), str_split($base32));

        return implode('', array_map(chr(...), self::regroup($values, 5, 8)));
    }

    /**
     * Teilt eine Folge von Bits neu auf, etwa Bytes in Fünfergruppen. Ein Rest, der keine ganze Gruppe füllt, entfällt;
     * die Schlüssel hier (20 Byte) gehen in beiden Richtungen auf.
     *
     * @param list<int> $values
     *
     * @return list<int>
     */
    private static function regroup(array $values, int $from, int $to): array
    {
        $groups = [];
        $buffer = 0;
        $bits = 0;
        foreach ($values as $value) {
            $buffer = $buffer << $from | $value;
            $bits += $from;
            while ($bits >= $to) {
                $bits -= $to;
                $groups[] = $buffer >> $bits;
                $buffer &= (1 << $bits) - 1;
            }
        }

        return $groups;
    }
}
