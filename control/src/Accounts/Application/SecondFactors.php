<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use App\Accounts\Domain\SecondFactor;
use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Infrastructure\Crypto;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Zweiter Faktor mit einer Authenticator-App: einrichten, prüfen, zurücksetzen. Ein Wiederherstellungscode ersetzt die
 * App ein Mal, etwa wenn das Telefon weg ist.
 */
final readonly class SecondFactors
{
    public const BY_CODE = 'code';
    public const BY_RECOVERY_CODE = 'recovery_code';

    /** Ohne Zeichen, die sich verwechseln lassen (i, l, o, 0, 1). 16 davon sind nicht zu erraten. */
    private const RECOVERY_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';
    private const RECOVERY_LENGTH = 16;
    private const RECOVERY_GROUP = 4;

    public function __construct(
        private EntityManagerInterface $em,
        private Crypto $crypto,
        private SettingsRegistry $settings,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    public function of(User $user): ?SecondFactor
    {
        return $this->em->getRepository(SecondFactor::class)->findOneBy(['user' => $user]);
    }

    /**
     * Schaltet den zweiten Faktor ein, wenn der Code zum neuen Schlüssel passt.
     *
     * @return list<string> Wiederherstellungscodes; lesbar gibt es sie nur dieses eine Mal
     */
    public function enable(User $user, string $secret, string $code): array
    {
        $this->requireNone($user);
        $step = Totp::match($secret, self::normalize($code), $this->currentStep(), $this->settings->int('auth.second_factor_tolerance'));
        if ($step === null) {
            $message = 'Der Code passt nicht. Nimm den Code, den die App gerade zeigt, und prüfe, ob die Uhrzeit deines Telefons stimmt.';
            throw ApiException::invalid($message, ['code' => $message]);
        }
        $codes = $this->newRecoveryCodes();
        $this->em->persist(new SecondFactor($user, $this->crypto->encrypt($secret), self::hashes($codes), $step, $this->clock->now()));
        $this->audit->record($user, 'second_factor.enabled', 'user', $user->id()->toRfc4122());
        $this->em->flush();

        return $codes;
    }

    public function requireNone(User $user): void
    {
        if ($this->of($user) !== null) {
            throw ApiException::conflict('second_factor_active', 'Der zweite Faktor ist für dein Konto schon eingeschaltet. Schalte ihn zuerst aus, wenn du eine andere App nutzen willst.');
        }
    }

    /**
     * Prüft einen Code aus der App oder einen Wiederherstellungscode und verbraucht ihn. Verbraucht wird in der Datenbank
     * in einem Schritt, damit zwei gleichzeitige Anmeldungen denselben Code nicht beide nutzen.
     *
     * @return self::BY_CODE|self::BY_RECOVERY_CODE|null womit die Prüfung gelang
     */
    public function redeem(SecondFactor $factor, string $input): ?string
    {
        $code = self::normalize($input);
        $connection = $this->em->getConnection();
        $id = $factor->id()->toRfc4122();
        if (preg_match('/^\d{'.Totp::DIGITS.'}$/', $code) === 1) {
            $step = Totp::match($this->crypto->decrypt($factor->secretEncrypted()), $code, $this->currentStep(), $this->settings->int('auth.second_factor_tolerance'));
            $used = $step !== null && $connection->executeStatement('UPDATE second_factors SET last_used_step = :step WHERE id = :id AND last_used_step < :step', ['step' => $step, 'id' => $id]) === 1;

            return $used ? self::BY_CODE : null;
        }
        $hash = self::hash($code);
        if ($connection->executeStatement('UPDATE second_factors SET recovery_codes = recovery_codes - :hash WHERE id = :id AND jsonb_exists(recovery_codes, :hash)', ['hash' => $hash, 'id' => $id]) !== 1) {
            return null;
        }
        $this->em->refresh($factor);

        return self::BY_RECOVERY_CODE;
    }

    /** @return list<string> neue Codes; alle bisherigen verfallen */
    public function renewRecoveryCodes(User $user): array
    {
        $factor = $this->require($user);
        $codes = $this->newRecoveryCodes();
        $factor->replaceRecoveryCodes(self::hashes($codes));
        $this->audit->record($user, 'second_factor.recovery_codes_renewed', 'user', $user->id()->toRfc4122());
        $this->em->flush();

        return $codes;
    }

    public function disable(User $user): void
    {
        $this->em->remove($this->require($user));
        $this->audit->record($user, 'second_factor.disabled', 'user', $user->id()->toRfc4122());
        $this->em->flush();
    }

    private function require(User $user): SecondFactor
    {
        return $this->of($user) ?? throw ApiException::conflict('second_factor_missing', 'Der zweite Faktor ist für dein Konto ausgeschaltet. Lade die Seite neu, dann siehst du den aktuellen Stand.');
    }

    private function currentStep(): int
    {
        return Totp::step($this->clock->now()->getTimestamp());
    }

    /** @return list<string> */
    private function newRecoveryCodes(): array
    {
        $codes = [];
        for ($i = $this->settings->int('auth.recovery_code_count'); $i > 0; --$i) {
            $code = '';
            for ($n = 0; $n < self::RECOVERY_LENGTH; ++$n) {
                $code .= self::RECOVERY_ALPHABET[random_int(0, \strlen(self::RECOVERY_ALPHABET) - 1)];
            }
            $codes[] = implode('-', str_split($code, self::RECOVERY_GROUP));
        }

        return $codes;
    }

    /** Leerzeichen, Bindestriche und Großbuchstaben spielen beim Abtippen keine Rolle. */
    private static function normalize(string $code): string
    {
        return strtolower((string) preg_replace('/[\s-]+/u', '', $code));
    }

    /**
     * @param list<string> $codes
     *
     * @return list<string>
     */
    private static function hashes(array $codes): array
    {
        return array_map(static fn (string $code): string => self::hash(self::normalize($code)), $codes);
    }

    private static function hash(string $normalized): string
    {
        return hash('sha256', $normalized);
    }
}
