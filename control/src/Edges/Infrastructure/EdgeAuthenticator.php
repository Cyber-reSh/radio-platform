<?php

declare(strict_types=1);

namespace App\Edges\Infrastructure;

use App\Edges\Application\EdgeCredentials;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Meldet einen Edge-Server an: mit seinem Token („Authorization: Bearer …“) oder, wie Icecast als Relay es schickt, mit
 * Name und Relay-Passwort („Authorization: Basic …“).
 */
final class EdgeAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    private const MESSAGE = 'Diese Zugangsdaten gehören zu keinem Edge-Server oder sind widerrufen. eas stellt sie beim Anlegen eines Servers aus und widerruft sie beim Abbau; den Stand zeigt die Seite „Edge-Server“.';

    public function __construct(private readonly EdgeCredentials $credentials)
    {
    }

    public function supports(Request $request): ?bool
    {
        return true;
    }

    public function authenticate(Request $request): Passport
    {
        $header = (string) $request->headers->get('Authorization', '');
        $hostname = null;
        if (str_starts_with($header, 'Bearer ')) {
            $hostname = $this->credentials->hostnameForToken(substr($header, 7));
        } elseif (str_starts_with($header, 'Basic ')) {
            $decoded = base64_decode(substr($header, 6), true);
            if (\is_string($decoded) && str_contains($decoded, ':')) {
                [$name, $password] = explode(':', $decoded, 2);
                $hostname = $this->credentials->hostnameForRelay($name, $password);
            }
        }
        if ($hostname === null) {
            throw new CustomUserMessageAuthenticationException(self::MESSAGE);
        }

        return new SelfValidatingPassport(new UserBadge('edge:'.$hostname, static fn () => new EdgeUser($hostname)));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return new JsonResponse(['error' => ['code' => 'invalid_credentials', 'message' => self::MESSAGE]], 401);
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new JsonResponse(['error' => ['code' => 'invalid_credentials', 'message' => self::MESSAGE]], 401);
    }
}
