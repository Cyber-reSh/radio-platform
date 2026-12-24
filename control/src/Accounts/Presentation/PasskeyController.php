<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Application\Passkeys;
use App\Accounts\Domain\Passkey;
use App\Accounts\Domain\User;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/** Passkeys des eigenen Kontos: ansehen, einrichten, umbenennen, entfernen. */
#[Route('/api/passkeys')]
final readonly class PasskeyController
{
    public function __construct(
        private Passkeys $passkeys,
        private PasskeyChallenge $challenge,
        private EntityManagerInterface $em,
        private AuditRecorder $audit,
    ) {
    }

    #[Route('', name: 'api_passkeys_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(['passkeys' => array_map(static fn (Passkey $p): array => $p->toArray(), $this->passkeys->of($user))]);
    }

    #[Route('/options', name: 'api_passkeys_options', methods: ['POST'])]
    public function options(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $options = $this->passkeys->creationOptions($user);
        $this->challenge->remember($request, PasskeyChallenge::REGISTER, $options);

        return JsonResponse::fromJsonString($options);
    }

    #[Route('', name: 'api_passkeys_add', methods: ['POST'])]
    public function add(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $input = JsonInput::of($request);
        $name = self::name($input);
        $passkey = $this->passkeys->register($user, $this->challenge->take($request, PasskeyChallenge::REGISTER), $input->raw('credential'), $name);

        return new JsonResponse($passkey->toArray(), 201);
    }

    #[Route('/{id}', name: 'api_passkeys_rename', methods: ['PATCH'])]
    public function rename(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $passkey = $this->find($id, $user);
        $name = self::name(JsonInput::of($request));
        $this->audit->record($user, 'passkey.renamed', 'user', $user->id()->toRfc4122(), ['old' => $passkey->name(), 'new' => $name]);
        $passkey->rename($name);
        $this->em->flush();

        return new JsonResponse($passkey->toArray());
    }

    #[Route('/{id}', name: 'api_passkeys_remove', methods: ['DELETE'])]
    public function remove(string $id, #[CurrentUser] User $user): Response
    {
        $passkey = $this->find($id, $user);
        $this->em->remove($passkey);
        $this->audit->record($user, 'passkey.removed', 'user', $user->id()->toRfc4122(), ['name' => $passkey->name()]);
        $this->em->flush();

        return new Response(null, 204);
    }

    /** Ein fremder Passkey bekommt dieselbe Antwort wie einer, den es nicht gibt. */
    private function find(string $id, User $user): Passkey
    {
        $passkey = Uuid::isValid($id) ? $this->em->find(Passkey::class, Uuid::fromString($id)) : null;
        if ($passkey === null || !$passkey->user()->id()->equals($user->id())) {
            throw ApiException::notFound('Diesen Passkey gibt es in deinem Konto nicht mehr. Lade die Seite neu, dann siehst du den aktuellen Stand.');
        }

        return $passkey;
    }

    private static function name(JsonInput $input): string
    {
        return $input->requiredString('name', 'Name des Passkeys', 60);
    }
}
