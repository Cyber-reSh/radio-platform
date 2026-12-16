<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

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
 * Meldet Knoten über „Authorization: Bearer <Token>“ an. Die Tokens stehen in INGEST_TOKENS als „knoten=token“,
 * durch Komma getrennt; jedes Token hat mindestens MIN_TOKEN_LENGTH Zeichen.
 */
final class IngestTokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public const MIN_TOKEN_LENGTH = 32;

    /** @var array<string, string> Knoten => Token */
    private array $tokens = [];

    /** Grund, warum INGEST_TOKENS nicht taugt, sonst null. */
    private ?string $configError = null;

    public function __construct(string $tokens)
    {
        foreach (array_filter(array_map('trim', explode(',', $tokens))) as $entry) {
            if (preg_match('~^([a-z0-9][a-z0-9-]{0,62})=(\S+)$~', $entry, $m) !== 1) {
                $this->configError = 'INGEST_TOKENS enthält einen Eintrag ohne die Form „knoten=token“. Erlaubt sind Kleinbuchstaben, Ziffern und Bindestriche im Namen.';
                break;
            }
            if (\strlen($m[2]) < self::MIN_TOKEN_LENGTH) {
                $this->configError = \sprintf('Das Token für den Knoten „%s“ in INGEST_TOKENS ist kürzer als %d Zeichen. Erzeuge es mit „openssl rand -hex 32“.', $m[1], self::MIN_TOKEN_LENGTH);
                break;
            }
            $this->tokens[$m[1]] = $m[2];
        }
    }

    public function supports(Request $request): ?bool
    {
        return true;
    }

    public function authenticate(Request $request): Passport
    {
        if ($this->configError !== null) {
            throw new CustomUserMessageAuthenticationException($this->configError.' Danach control neu starten.');
        }
        $header = (string) $request->headers->get('Authorization', '');
        if (!str_starts_with($header, 'Bearer ')) {
            throw new CustomUserMessageAuthenticationException('Es fehlt das Token im Kopf „Authorization: Bearer …“. Prüfe INGEST_TOKEN in der Umgebung von Vector.');
        }
        $given = substr($header, 7);
        foreach ($this->tokens as $node => $token) {
            if (hash_equals($token, $given)) {
                return new SelfValidatingPassport(new UserBadge('ingest:'.$node, static fn () => new IngestNode($node)));
            }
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
