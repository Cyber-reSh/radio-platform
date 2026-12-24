<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Application\LoginLinks;
use App\Accounts\Application\Passkeys;
use App\Accounts\Infrastructure\DirectLogin;
use App\Shared\Application\ApiException;
use App\Shared\Presentation\JsonInput;
use App\Shared\Presentation\LinkToken;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Anmeldung ohne Passwort: mit einem Passkey oder über einen einmaligen Link. */
final readonly class DirectLoginController
{
    private const PASSKEY = 'passkey';
    private const LINK = 'link';

    public function __construct(
        private DirectLogin $directLogin,
        private Passkeys $passkeys,
        private PasskeyChallenge $challenge,
        private LoginLinks $links,
    ) {
    }

    #[Route('/api/login/passkey/options', name: 'api_login_passkey_options', methods: ['POST'])]
    public function passkeyOptions(Request $request): JsonResponse
    {
        $this->directLogin->guard($request, self::PASSKEY);
        $options = $this->passkeys->requestOptions();
        $this->challenge->remember($request, PasskeyChallenge::LOGIN, $options);

        return JsonResponse::fromJsonString($options);
    }

    #[Route('/api/login/passkey', name: 'api_login_passkey', methods: ['POST'])]
    public function passkey(Request $request): Response
    {
        $this->directLogin->guard($request, self::PASSKEY);
        $user = $this->passkeys->verify($this->challenge->take($request, PasskeyChallenge::LOGIN), JsonInput::of($request)->raw('credential'));
        if ($user === null) {
            $this->directLogin->recordFailure($request, self::PASSKEY);
            throw new ApiException(401, 'passkey_rejected', 'Dieser Passkey gehört zu keinem Konto oder ließ sich nicht prüfen. Melde dich mit deinem Passwort an; unter „Mein Konto“ siehst du, welche Passkeys gelten, und kannst einen neuen einrichten.');
        }

        return $this->directLogin->login($request, $user, self::PASSKEY);
    }

    /** Token des Links in der Kopfzeile X-Link-Token. */
    #[Route('/api/login/link', name: 'api_login_link', methods: ['POST'])]
    public function link(Request $request): Response
    {
        $this->directLogin->guard($request, self::LINK);
        try {
            $user = $this->links->redeem(LinkToken::from($request));
        } catch (ApiException $e) {
            $this->directLogin->recordFailure($request, self::LINK);
            throw $e;
        }

        return $this->directLogin->login($request, $user, self::LINK);
    }
}
