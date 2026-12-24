<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure;

use App\Accounts\Application\InvitationClaims;
use App\Accounts\Application\LoginThrottle;
use App\Accounts\Application\SecondFactorDuty;
use App\Accounts\Application\SecondFactors;
use App\Accounts\Domain\User;
use App\Accounts\Presentation\UserPresenter;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Anmeldung mit E-Mail und Passwort über POST /api/login. Antwortet mit JSON, begrenzt Fehlversuche. Hat das Konto einen
 * zweiten Faktor, gehört dessen Code in dieselbe Anfrage; ohne ihn nennt die Antwort, dass er fehlt.
 */
final class LoginAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public const ACCOUNT_LIMIT = 'auth.login_account_attempts';
    public const EMAIL_ATTRIBUTE = '_login_email';
    /** Weg der Anmeldung fürs Protokoll; ohne Angabe war es das Passwort. */
    public const METHOD_ATTRIBUTE = '_login_method';
    private const SECOND_FACTOR_LIMIT = 'auth.second_factor_attempts';
    private const CODE_ATTRIBUTE = 'second_factor_code';
    private const USED_FACTOR_ATTRIBUTE = 'second_factor';

    public function __construct(
        private readonly LoginThrottle $throttle,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly AuditRecorder $audit,
        private readonly InvitationClaims $claims,
        private readonly SecondFactors $secondFactors,
        private readonly SecondFactorDuty $duty,
        private readonly UserPresenter $presenter,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->getPathInfo() === '/api/login' && $request->isMethod('POST');
    }

    public function authenticate(Request $request): Passport
    {
        $input = JsonInput::of($request);
        $email = mb_strtolower(trim((string) $input->raw('email')));
        $password = (string) $input->raw('password');
        $request->attributes->set(self::EMAIL_ATTRIBUTE, $email);

        if ($this->throttle->isBlocked($this->throttleKey($request))
            || ($email !== '' && $this->throttle->isBlocked(self::accountKey($email), self::ACCOUNT_LIMIT))) {
            throw new LoginRefused(429, 'too_many_attempts', sprintf(
                'Zu viele Versuche. Warte %d Minuten oder setze dein Passwort über „Passwort vergessen“ zurück.',
                $this->throttle->windowMinutes(),
            ));
        }
        if ($email === '' || $password === '') {
            throw new LoginRefused(422, 'invalid_input', 'Bitte gib E-Mail und Passwort ein.');
        }

        $passport = new Passport(new UserBadge($email), new PasswordCredentials($password));
        $code = $input->raw('code');
        $passport->setAttribute(self::CODE_ATTRIBUTE, \is_string($code) ? trim($code) : '');

        return $passport;
    }

    /**
     * Läuft, sobald das Passwort stimmt: Erst jetzt erfährt die Person etwas über Sperre und zweiten Faktor. Offene
     * Einladungen löst es ein, bevor die Sitzung die Rechte des Kontos festhält; spätere Änderungen beendeten sie.
     */
    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();
        $factor = $user instanceof User && $passport->hasBadge(PasswordCredentials::class)
            ? $this->checkSecondStep($user, (string) $passport->getAttribute(self::CODE_ATTRIBUTE, ''))
            : null;
        if ($user instanceof User && $this->claims->claim($user) > 0) {
            $this->em->flush();
            $this->em->refresh($user);
        }
        $token = parent::createToken($passport, $firewallName);
        if ($factor !== null) {
            $token->setAttribute(self::USED_FACTOR_ATTRIBUTE, $factor);
        }

        return $token;
    }

    /** @return string|null womit der zweite Faktor bestätigt ist; null, wenn das Konto keinen hat */
    private function checkSecondStep(User $user, string $code): ?string
    {
        if ($user->isLocked()) {
            throw new LoginRefused(403, 'account_locked', DirectLogin::LOCKED);
        }
        $factor = $this->secondFactors->of($user);
        if ($factor === null) {
            return null;
        }
        if ($code === '') {
            throw new LoginRefused(401, 'second_factor_required', 'Gib jetzt den Code aus deiner Authenticator-App ein.');
        }
        $key = 'second_factor|'.$user->id()->toRfc4122();
        if ($this->throttle->isBlocked($key, self::SECOND_FACTOR_LIMIT)) {
            throw new LoginRefused(429, 'too_many_attempts', sprintf('Zu viele falsche Codes. Warte %d Minuten und nimm dann den Code, den die App gerade zeigt.', $this->throttle->windowMinutes()));
        }
        $used = $this->secondFactors->redeem($factor, $code);
        if ($used === null) {
            $this->throttle->recordFailure($key, self::SECOND_FACTOR_LIMIT);
            throw new LoginRefused(401, 'second_factor_rejected', 'Der Code stimmt nicht oder ist schon benutzt. Warte auf den nächsten Code in der App oder nimm einen Wiederherstellungscode.', true);
        }
        $this->throttle->clear($key, self::SECOND_FACTOR_LIMIT);

        return $used;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // Die Sperre der Adresse läuft weiter: Sonst setzte ein gültiges Konto sie für Versuche an fremden Konten zurück.
        $this->throttle->clear(self::accountKey((string) $request->attributes->get(self::EMAIL_ATTRIBUTE)), self::ACCOUNT_LIMIT);
        $user = $token->getUser();
        if (!$user instanceof User) {
            return null;
        }
        $user->recordLogin($this->clock->now());
        $method = (string) $request->attributes->get(self::METHOD_ATTRIBUTE, 'password');
        $this->duty->rememberMethod($method);
        $details = ['method' => $method];
        if ($token->hasAttribute(self::USED_FACTOR_ATTRIBUTE)) {
            $details['second_factor'] = $token->getAttribute(self::USED_FACTOR_ATTRIBUTE);
        }
        $this->audit->record($user, 'auth.login', 'user', $user->id()->toRfc4122(), $details);
        $this->em->flush();

        return new JsonResponse($this->presenter->me($user));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($exception instanceof LoginRefused) {
            if ($exception->isFailure) {
                $this->throttle->recordFailure($this->throttleKey($request));
            }

            return new JsonResponse(['error' => ['code' => $exception->errorCode, 'message' => $exception->getMessageKey()]], $exception->status);
        }
        $this->throttle->recordFailure($this->throttleKey($request));
        $this->throttle->recordFailure(self::accountKey((string) $request->attributes->get(self::EMAIL_ATTRIBUTE)), self::ACCOUNT_LIMIT);

        return new JsonResponse(['error' => [
            'code' => 'invalid_credentials',
            'message' => 'E-Mail oder Passwort stimmen nicht. Prüfe deine Eingabe oder setze dein Passwort über „Passwort vergessen“ zurück.',
        ]], 401);
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new JsonResponse(['error' => [
            'code' => 'not_logged_in',
            'message' => 'Du bist nicht angemeldet. Melde dich an und versuch es noch einmal.',
        ]], 401);
    }

    /** Schlüssel der Sperre je Konto, auch für Adressen ohne Konto, damit die Antwort nichts verrät. */
    public static function accountKey(string $email): string
    {
        return 'account|'.mb_strtolower($email);
    }

    private function throttleKey(Request $request): string
    {
        return 'login|'.($request->getClientIp() ?? 'unknown');
    }
}
