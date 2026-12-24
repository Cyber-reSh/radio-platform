<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use App\Accounts\Domain\Passkey;
use App\Accounts\Domain\User;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Application\UniqueConflicts;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Passkeys einrichten und prüfen (WebAuthn). Der Passkey liegt samt Konto auf dem Gerät, deshalb braucht die Anmeldung
 * keine E-Mail-Adresse. Das Gerät muss die Person prüfen (Fingerabdruck, Gesicht, PIN); damit ersetzt der Passkey das
 * Passwort. Die Aufgabe (Challenge) hält der Aufrufer bis zur Antwort in der Sitzung.
 */
final class Passkeys
{
    private const CHALLENGE_BYTES = 32;
    /** Nummern der Verfahren nach COSE: ES256 (die meisten Geräte) und RS256 (ältere Windows-Rechner). */
    private const ALGORITHMS = [-7, -257];

    private ?SerializerInterface $serializer = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RelyingParty $relyingParty,
        private readonly SettingsRegistry $settings,
        private readonly AuditRecorder $audit,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return list<Passkey> */
    public function of(User $user): array
    {
        return $this->em->getRepository(Passkey::class)->findBy(['user' => $user], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    /** Aufgabe für das Gerät, das einen neuen Passkey anlegen soll, als JSON für den Browser. */
    public function creationOptions(User $user): string
    {
        $existing = $this->of($user);
        $limit = $this->settings->int('auth.passkey_limit');
        if (\count($existing) >= $limit) {
            throw ApiException::conflict('passkey_limit', sprintf('Dein Konto hat schon %s, mehr erlaubt die Plattform nicht. Entferne einen, den du nicht mehr brauchst; ein Betreiber kann die Grenze in den Einstellungen ändern.', $limit === 1 ? '1 Passkey' : $limit.' Passkeys'));
        }

        return $this->serializer()->serialize(PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($this->settings->string('platform.name'), $this->relyingParty->id),
            PublicKeyCredentialUserEntity::create($user->email(), $user->id()->toBinary(), $user->name()),
            random_bytes(self::CHALLENGE_BYTES),
            array_map(static fn (int $algorithm): PublicKeyCredentialParameters => PublicKeyCredentialParameters::create('public-key', $algorithm), self::ALGORITHMS),
            AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            array_map(fn (Passkey $passkey) => $this->load($passkey)->getPublicKeyCredentialDescriptor(), $existing),
            $this->timeoutMs(),
        ), JsonEncoder::FORMAT);
    }

    /** Prüft die Antwort des Geräts und speichert den neuen Passkey. */
    public function register(User $user, string $options, mixed $credential, string $name): Passkey
    {
        try {
            $response = $this->response($credential, AuthenticatorAttestationResponse::class);
            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies()->creationCeremony())->check(
                $response['response'],
                $this->serializer()->deserialize($options, PublicKeyCredentialCreationOptions::class, JsonEncoder::FORMAT),
                $this->relyingParty->id,
            );
        } catch (\Throwable $e) {
            $this->logRejection('eingerichtet', $e);
            throw new ApiException(422, 'passkey_rejected', sprintf('Der Passkey ließ sich nicht prüfen und ist nicht gespeichert. Öffne die Oberfläche unter %s und versuch es noch einmal; bleibt es dabei, nimm ein anderes Gerät.', $this->relyingParty->origin));
        }
        $credentialId = self::encodeId($record->publicKeyCredentialId);
        if ($this->em->getRepository(Passkey::class)->findOneBy(['credentialId' => $credentialId]) !== null) {
            throw ApiException::conflict(...UniqueConflicts::MESSAGES['passkeys_credential_key']);
        }
        $passkey = new Passkey($user, $credentialId, $this->dump($record), $name, $this->clock->now());
        $this->em->persist($passkey);
        $this->audit->record($user, 'passkey.added', 'user', $user->id()->toRfc4122(), ['name' => $name]);
        $this->em->flush();

        return $passkey;
    }

    /** Aufgabe für die Anmeldung, als JSON für den Browser. Sie nennt kein Konto; das Gerät schlägt passende Passkeys vor. */
    public function requestOptions(): string
    {
        return $this->serializer()->serialize(PublicKeyCredentialRequestOptions::create(
            random_bytes(self::CHALLENGE_BYTES),
            $this->relyingParty->id,
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: $this->timeoutMs(),
        ), JsonEncoder::FORMAT);
    }

    /** Konto zur Antwort des Geräts, oder null, wenn sie nicht stimmt. */
    public function verify(string $options, mixed $credential): ?User
    {
        try {
            $answer = $this->response($credential, AuthenticatorAssertionResponse::class);
            $passkey = $this->em->getRepository(Passkey::class)->findOneBy(['credentialId' => self::encodeId($answer['id'])]);
            if ($passkey === null) {
                $this->logger->info('Anmeldung mit einem Passkey abgelehnt: Diese Kennung gehört zu keinem Konto.');

                return null;
            }
            $record = AuthenticatorAssertionResponseValidator::create($this->ceremonies()->requestCeremony())->check(
                $this->load($passkey),
                $answer['response'],
                $this->serializer()->deserialize($options, PublicKeyCredentialRequestOptions::class, JsonEncoder::FORMAT),
                $this->relyingParty->id,
                // Kein Konto vorgegeben: Die Bibliothek verlangt dann, dass das Gerät das Konto nennt und es passt.
                null,
            );
        } catch (\Throwable $e) {
            $this->logRejection('geprüft', $e);

            return null;
        }
        $passkey->recordUse($this->dump($record), $this->clock->now());
        $this->em->flush();

        return $passkey->user();
    }

    /**
     * Antwort des Browsers als Objekt der Bibliothek.
     *
     * @template T of AuthenticatorAttestationResponse|AuthenticatorAssertionResponse
     *
     * @param class-string<T> $type
     *
     * @return array{id: string, response: T}
     */
    private function response(mixed $credential, string $type): array
    {
        if (!\is_array($credential) || !\is_array($credential['response'] ?? null)) {
            throw new \InvalidArgumentException('Die Antwort des Geräts fehlt oder hat die falsche Form.');
        }
        $required = $type === AuthenticatorAttestationResponse::class ? ['clientDataJSON', 'attestationObject'] : ['clientDataJSON', 'authenticatorData', 'signature'];
        foreach ([[$credential, ['id', 'rawId', 'type']], [$credential['response'], $required]] as [$part, $keys]) {
            foreach ($keys as $key) {
                if (!\is_string($part[$key] ?? null)) {
                    throw new \InvalidArgumentException(sprintf('In der Antwort des Geräts fehlt „%s“.', $key));
                }
            }
        }
        $parsed = $this->serializer()->deserialize(json_encode($credential, \JSON_THROW_ON_ERROR), PublicKeyCredential::class, JsonEncoder::FORMAT);
        if (!$parsed->response instanceof $type) {
            throw new \InvalidArgumentException('Die Antwort des Geräts gehört zu einem anderen Vorgang.');
        }

        return ['id' => $parsed->rawId, 'response' => $parsed->response];
    }

    private function ceremonies(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins([$this->relyingParty->origin]);

        return $factory;
    }

    private function load(Passkey $passkey): CredentialRecord
    {
        return $this->serializer()->deserialize(json_encode($passkey->record(), \JSON_THROW_ON_ERROR), CredentialRecord::class, JsonEncoder::FORMAT);
    }

    /** @return array<string, mixed> */
    private function dump(CredentialRecord $record): array
    {
        return json_decode($this->serializer()->serialize($record, JsonEncoder::FORMAT), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(new AttestationStatementSupportManager([new NoneAttestationStatementSupport()])))->create();
    }

    /** @return positive-int */
    private function timeoutMs(): int
    {
        return max(1, $this->settings->int('auth.passkey_timeout_seconds')) * 1000;
    }

    private function logRejection(string $step, \Throwable $e): void
    {
        $this->logger->warning(sprintf('Ein Passkey konnte nicht %s werden: {reason}', $step), ['reason' => $e->getMessage(), 'exception' => $e]);
    }

    private static function encodeId(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
