<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure;

use App\Accounts\Application\InvitationClaims;
use App\Accounts\Application\LoginThrottle;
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
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Anmeldung mit E-Mail und Passwort über POST /api/login. Antwortet mit JSON, begrenzt Fehlversuche.
 */
final class LoginAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public const ACCOUNT_LIMIT = 'auth.login_account_attempts';
    public const EMAIL_ATTRIBUTE = '_login_email';
    /** Weg der Anmeldung fürs Protokoll; ohne Angabe war es das Passwort. */
    public const METHOD_ATTRIBUTE = '_login_method';

    public function __construct(
        private readonly LoginThrottle $throttle,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly AuditRecorder $audit,
        private readonly InvitationClaims $claims,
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
            throw new CustomUserMessageAuthenticationException(sprintf(
                'Zu viele Versuche. Warte %d Minuten oder setze dein Passwort über „Passwort vergessen“ zurück.',
                $this->throttle->windowMinutes(),
            ), [], 429);
        }
        if ($email === '' || $password === '') {
            throw new CustomUserMessageAuthenticationException('Bitte gib E-Mail und Passwort ein.', [], 422);
        }

        return new Passport(new UserBadge($email), new PasswordCredentials($password));
    }

    /** Löst offene Einladungen ein, bevor die Sitzung die Rechte des Kontos festhält; spätere Änderungen beendeten sie. */
    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();
        if ($user instanceof User && $this->claims->claim($user) > 0) {
            $this->em->flush();
            $this->em->refresh($user);
        }

        return parent::createToken($passport, $firewallName);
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
        $this->audit->record($user, 'auth.login', 'user', $user->id()->toRfc4122(), ['method' => $request->attributes->get(self::METHOD_ATTRIBUTE, 'password')]);
        $this->em->flush();

        return new JsonResponse(UserPresenter::me($user));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($exception instanceof CustomUserMessageAuthenticationException && \in_array($exception->getCode(), [422, 429], true)) {
            $code = $exception->getCode() === 429 ? 'too_many_attempts' : 'invalid_input';

            return new JsonResponse(['error' => ['code' => $code, 'message' => $exception->getMessageKey()]], $exception->getCode());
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
