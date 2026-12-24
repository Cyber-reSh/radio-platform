<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Application\LoginThrottle;
use App\Accounts\Application\OperatorExists;
use App\Accounts\Application\PasswordPolicy;
use App\Accounts\Application\SetupCode;
use App\Accounts\Domain\User;
use App\Accounts\Infrastructure\LoginAuthenticator;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

final readonly class SetupController
{
    public function __construct(
        private SetupCode $setupCode,
        private OperatorExists $operatorExists,
        private PasswordPolicy $passwordPolicy,
        private UserPasswordHasherInterface $hasher,
        private EntityManagerInterface $em,
        private AuditRecorder $audit,
        private Security $security,
        private ClockInterface $clock,
        private LoginThrottle $throttle,
        private UserPresenter $presenter,
    ) {
    }

    #[Route('/api/setup', name: 'api_setup', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        if ($this->operatorExists->check()) {
            throw ApiException::notFound('Die Ersteinrichtung ist abgeschlossen. Melde dich mit deinem Konto an.');
        }
        $throttleKey = 'setup|'.($request->getClientIp() ?? 'unknown');
        if ($this->throttle->isBlocked($throttleKey)) {
            throw new ApiException(429, 'too_many_attempts', sprintf('Zu viele Versuche. Warte %d Minuten und versuch es dann noch einmal.', $this->throttle->windowMinutes()));
        }

        $input = JsonInput::of($request);
        $code = $input->requiredString('code', 'Einrichtungscode', 64);
        if (!$this->setupCode->matches($code)) {
            $this->throttle->recordFailure($throttleKey);
            throw new ApiException(403, 'setup_code_invalid', 'Der Einrichtungscode stimmt nicht. Hol ihn auf dem Server mit „bin/console app:setup-code“.');
        }
        $name = $input->requiredString('name', 'Name', 120);
        $email = $input->email('email');
        $password = (string) $input->raw('password');
        if (($problem = $this->passwordPolicy->check($password)) !== null) {
            throw ApiException::invalid($problem, ['password' => $problem]);
        }

        $user = new User($email, $name, true, $this->clock->now());
        $user->setPasswordHash($this->hasher->hashPassword($user, $password));
        $this->em->persist($user);
        $this->audit->record($user, 'setup.completed', 'user', $user->id()->toRfc4122(), ['email' => $email]);
        $this->em->flush();
        $this->setupCode->consume();
        $this->operatorExists->reset();
        $this->throttle->clear($throttleKey);

        $this->security->login($user, LoginAuthenticator::class, 'main');

        return new JsonResponse($this->presenter->me($user), 201);
    }
}
