<?php

declare(strict_types=1);

namespace App\Shared\Presentation;

use App\Shared\Application\ApiException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Token aus einem Link per Mail oder Freigabe. Es steht im Fragment der Adresse (`/invite#…`), das der Browser nie an
 * einen Server schickt, und kommt als Kopfzeile bei der API an. So landet es in keinem Zugriffsprotokoll.
 */
final class LinkToken
{
    public const HEADER = 'X-Link-Token';

    public static function from(Request $request): string
    {
        $token = (string) $request->headers->get(self::HEADER, '');
        if (preg_match('~^[a-f0-9]{64}$~', $token) !== 1) {
            throw ApiException::notFound('Dieser Link ist unvollständig. Prüf, ob er ganz kopiert ist, oder lass dir einen neuen schicken.');
        }

        return $token;
    }
}
