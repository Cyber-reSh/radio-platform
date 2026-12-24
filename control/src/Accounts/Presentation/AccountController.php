<?php

declare(strict_types=1);

namespace App\Accounts\Presentation;

use App\Accounts\Application\PasswordConfirmation;
use App\Accounts\Application\PasswordPolicy;
use App\Accounts\Application\PasswordResetLinks;
use App\Accounts\Application\SecondFactors;
use App\Accounts\Application\Totp;
use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Das eigene Konto: Name, Passwort, Sitzungen und zweiter Faktor. */
#[Route('/api/account')]
final readonly class AccountController
{
    public function __construct(
        private EntityManagerInterface $em,
        private AuditRecorder $audit,
        private UserPresenter $presenter,
        private PasswordConfirmation $confirmation,
        private PasswordPolicy $passwordPolicy,
        private PasswordResetLinks $resetLinks,
        private UserPasswordHasherInterface $hasher,
        private SecondFactors $secondFactors,
        private SecondFactorSetup $setup,
        private SettingsRegistry $settings,
    ) {
    }

    #[Route('', name: 'api_account_update', methods: ['PATCH'])]
    public function update(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $name = JsonInput::of($request)->requiredString('name', 'Name', 120);
        if ($name !== $user->name()) {
            $this->audit->record($user, 'account.renamed', 'user', $user->id()->toRfc4122(), ['old' => $user->name(), 'new' => $name]);
            $user->rename($name);
            $this->em->flush();
        }

        return new JsonResponse($this->presenter->me($user));
    }

    /** Das neue Passwort beendet alle anderen Sitzungen; diese läuft weiter, weil sie das geänderte Konto speichert. */
    #[Route('/password', name: 'api_account_password', methods: ['POST'])]
    public function password(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $input = JsonInput::of($request);
        $this->confirmation->require($user, $input);
        $password = (string) $input->raw('password');
        $problem = $password === $input->raw(PasswordConfirmation::FIELD)
            ? 'Das ist schon dein Passwort. Wähle ein neues, wenn du es ändern willst.'
            : $this->passwordPolicy->check($password);
        if ($problem !== null) {
            throw ApiException::invalid($problem, ['password' => $problem]);
        }
        $user->setPasswordHash($this->hasher->hashPassword($user, $password));
        $this->resetLinks->invalidateOpen($user);
        $this->audit->record($user, 'password.changed', 'user', $user->id()->toRfc4122());
        $this->em->flush();
        $request->getSession()->migrate(true);

        return new JsonResponse(['message' => 'Dein Passwort ist geändert. Auf allen anderen Geräten bist du jetzt abgemeldet.']);
    }

    #[Route('/other-sessions', name: 'api_account_end_other_sessions', methods: ['DELETE'])]
    public function endOtherSessions(#[CurrentUser] User $user): JsonResponse
    {
        $user->endSessions();
        $this->audit->record($user, 'account.sessions_ended', 'user', $user->id()->toRfc4122());
        $this->em->flush();

        return new JsonResponse(['message' => 'Auf allen anderen Geräten bist du jetzt abgemeldet.']);
    }

    /** Neuer Schlüssel für die App. Er gilt erst, wenn ein Code daraus ihn bestätigt. */
    #[Route('/second-factor/begin', name: 'api_account_second_factor_begin', methods: ['POST'])]
    public function beginSecondFactor(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->secondFactors->requireNone($user);
        $this->confirmation->require($user, JsonInput::of($request));
        $secret = Totp::newSecret();
        $this->setup->remember($request, $secret);

        return new JsonResponse(['secret' => $secret, 'uri' => Totp::uri($this->settings->string('platform.name'), $user->email(), $secret)]);
    }

    #[Route('/second-factor', name: 'api_account_second_factor_enable', methods: ['POST'])]
    public function enableSecondFactor(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $code = JsonInput::of($request)->requiredString('code', 'Code aus der App', 20);
        $codes = $this->secondFactors->enable($user, $this->setup->secret($request), $code);
        $this->setup->forget($request);

        return new JsonResponse(['recovery_codes' => $codes], 201);
    }

    #[Route('/second-factor/recovery-codes', name: 'api_account_recovery_codes', methods: ['POST'])]
    public function renewRecoveryCodes(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->confirmation->require($user, JsonInput::of($request));

        return new JsonResponse(['recovery_codes' => $this->secondFactors->renewRecoveryCodes($user)]);
    }

    #[Route('/second-factor/disable', name: 'api_account_second_factor_disable', methods: ['POST'])]
    public function disableSecondFactor(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->confirmation->require($user, JsonInput::of($request));
        $this->secondFactors->disable($user);

        return new JsonResponse(['message' => 'Der zweite Faktor ist ausgeschaltet. Zum Anmelden genügt wieder dein Passwort.']);
    }
}
