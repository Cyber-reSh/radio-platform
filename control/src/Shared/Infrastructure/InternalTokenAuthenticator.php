<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure;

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
 * Meldet interne Dienste über „Authorization: Bearer <Token>“ an. Jede Anfrage unter /api/internal/ braucht ein Token.
 */
final class InternalTokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    /** @param array<string, string> $tokens Name des Dienstes => Token */
    public function __construct(private readonly array $tokens)
    {
    }

    public function supports(Request $request): ?bool
    {
        return true;
    }

    public function authenticate(Request $request): Passport
    {
        $header = (string) $request->headers->get('Authorization', '');
        if (!str_starts_with($header, 'Bearer ')) {
            throw new CustomUserMessageAuthenticationException('Es fehlt das Token im Kopf „Authorization: Bearer …“.');
        }
        $given = substr($header, 7);
        foreach ($this->tokens as $name => $token) {
            if (\strlen($token) >= 16 && hash_equals($token, $given)) {
                return new SelfValidatingPassport(new UserBadge('internal:'.$name, static fn () => new InternalClient($name)));
            }
        }

        throw new CustomUserMessageAuthenticationException('Das Token ist ungültig. Prüfe INTERNAL_TOKEN_* in der Umgebung des Dienstes und von control.');
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return new JsonResponse(['error' => ['code' => 'invalid_token', 'message' => strtr($exception->getMessageKey(), $exception->getMessageData())]], 401);
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new JsonResponse(['error' => ['code' => 'invalid_token', 'message' => 'Es fehlt das Token im Kopf „Authorization: Bearer …“.']], 401);
    }
}
