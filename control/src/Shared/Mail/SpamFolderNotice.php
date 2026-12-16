<?php

declare(strict_types=1);

namespace App\Shared\Mail;

/**
 * Hinweis für jede Meldung, die eine Mail ankündigt. Der Wächter-Test SpamFolderNoticeGuardTest verlangt ihn.
 */
final class SpamFolderNotice
{
    public const TEXT = 'Falls die Mail nicht ankommt, sieh bitte auch im Spam- oder Werbeordner nach.';

    public static function append(string $message): string
    {
        return rtrim($message).' '.self::TEXT;
    }
}
