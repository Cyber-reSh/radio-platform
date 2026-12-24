<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use App\Accounts\Domain\LoginLink;
use App\Accounts\Domain\User;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Application\PlatformConfig;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Einmalige Links, die ein Konto direkt anmelden. Ausstellen kann sie nur, wer Zugang zum Server hat. */
final readonly class LoginLinks
{
    private const NEW_LINK = 'Einen neuen erzeugst du auf dem Server mit „bin/console app:login-link <E-Mail>“, oder du meldest dich mit Passwort oder Passkey an.';

    public function __construct(
        private EntityManagerInterface $em,
        private PlatformConfig $platform,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    /** Adresse des neuen Links. Das Token steht im Fragment, das der Browser nie an einen Server schickt. */
    public function create(User $user, int $minutes): string
    {
        $token = bin2hex(random_bytes(32));
        $now = $this->clock->now();
        $this->em->persist(new LoginLink(hash('sha256', $token), $user, $now, $now->modify(sprintf('+%d minutes', $minutes))));
        $this->audit->record(null, 'login_link.created', 'user', $user->id()->toRfc4122(), ['email' => $user->email()]);
        $this->em->flush();

        return sprintf('https://%s/login/link#%s', $this->platform->appHost, $token);
    }

    /** Löst den Link ein. Kommen zwei Anfragen gleichzeitig, gewinnt in der Datenbank genau eine. */
    public function redeem(string $token): User
    {
        $hash = hash('sha256', $token);
        $now = $this->clock->now();
        $redeemed = $this->em->getConnection()->executeStatement(
            'UPDATE login_links SET used_at = :now WHERE token_hash = :hash AND used_at IS NULL AND expires_at > :now',
            ['now' => $now, 'hash' => $hash],
            ['now' => Types::DATETIMETZ_IMMUTABLE],
        );
        $link = $this->em->getRepository(LoginLink::class)->findOneBy(['tokenHash' => $hash]);
        if ($link === null) {
            throw ApiException::notFound('Diesen Anmeldelink gibt es nicht. Prüf, ob er ganz kopiert ist. '.self::NEW_LINK);
        }
        if ($redeemed === 1) {
            return $link->user();
        }

        throw $link->isUsed()
            ? new ApiException(410, 'login_link_used', 'Dieser Anmeldelink wurde schon benutzt; er gilt nur ein Mal. '.self::NEW_LINK)
            : new ApiException(410, 'login_link_expired', 'Dieser Anmeldelink ist abgelaufen. '.self::NEW_LINK);
    }
}
