<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use App\Edges\Application\EdgeCredentials;
use App\Stats\Application\IngestTokens;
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
 * Meldet Knoten über „Authorization: Bearer <Token>“ an: feste Knoten aus INGEST_TOKENS, Edge-Server mit dem Token,
 * das control ihnen ausgestellt hat.
 */
final class IngestTokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(private readonly IngestTokens $tokens, private readonly EdgeCredentials $edges)
    {
    }

    public function supports(Request $request): ?bool
    {
        return true;
    }

    public function authenticate(Request $request): Passport
    {
        if ($this->tokens->error() !== null) {
            throw new CustomUserMessageAuthenticationException($this->tokens->error().' Danach control neu starten.');
        }
        $header = (string) $request->headers->get('Authorization', '');
        if (!str_starts_with($header, 'Bearer ')) {
            throw new CustomUserMessageAuthenticationException('Es fehlt das Token im Kopf „Authorization: Bearer …“. Prüfe INGEST_TOKEN in der Umgebung von Vector.');
        }
        $node = $this->tokens->nodeFor(substr($header, 7)) ?? $this->edges->hostnameForToken(substr($header, 7));
        if ($node !== null) {
            return new SelfValidatingPassport(new UserBadge('ingest:'.$node, static fn () => new IngestNode($node)));
        }

        throw new CustomUserMessageAuthenticationException('Dieses Token gehört zu keinem Knoten. Trag es in INGEST_TOKENS von control als „knoten=token“ ein oder prüfe INGEST_TOKEN bei Vector.');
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
        return new JsonResponse(['error' => ['code' => 'invalid_token', 'message' => 'Es fehlt das Token im Kopf „Authorization: Bearer …“. Prüfe INGEST_TOKEN in der Umgebung von Vector.']], 401);
    }
}
