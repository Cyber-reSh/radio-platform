<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Accounts\Domain\Membership;
use App\Accounts\Domain\User;
use App\Stations\Application\StationFactory;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Grundlage für Tests der API: echter Kernel, echte Datenbank (jeder Test in einer Transaktion), Anmeldung per Sitzung.
 */
abstract class ApiTestCase extends WebTestCase
{
    protected KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->client->disableReboot();
        // Zwischenspeicher (Ratenbegrenzung, Live-Daten) gilt nur für einen Test.
        static::getContainer()->get('cache.app')->clear();
    }

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    protected function service(string $id): object
    {
        /** @var T */
        return static::getContainer()->get($id);
    }

    protected function createUser(string $email = 'betrieb@example.org', bool $operator = true, string $password = 'ein langes Passwort', string $name = 'Test Betrieb'): User
    {
        $user = new User($email, $name, $operator, new \DateTimeImmutable());
        $user->setPasswordHash($this->service(UserPasswordHasherInterface::class)->hashPassword($user, $password));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    protected function createStation(string $slug = 'visador', string $name = 'Visador Radio'): Station
    {
        $station = $this->service(StationFactory::class)->create($slug, $name, null);
        $this->em()->flush();

        return $station;
    }

    protected function addMember(User $user, Station $station, string $role): void
    {
        $this->em()->persist(new Membership($user, $station, $role, new \DateTimeImmutable()));
        $this->em()->flush();
        $this->em()->refresh($user);
    }

    protected function login(User $user): void
    {
        $this->client->loginUser($user, 'main');
    }

    /**
     * @param array<array-key, mixed>|null $body
     * @param array<string, string>     $headers
     */
    protected function json(string $method, string $uri, ?array $body = null, array $headers = []): mixed
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $this->client->request($method, $uri, [], [], $server, $body === null ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $content = (string) $this->client->getResponse()->getContent();

        return $content === '' ? null : json_decode($content, true);
    }

    /** Text der Mail Nummer $index, die im Test verschickt wurde. */
    protected function mailText(int $index = 0): string
    {
        $message = self::getMailerMessage($index);
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $message, sprintf('Es wurde keine Mail Nummer %d verschickt.', $index));

        return (string) $message->getTextBody();
    }

    /** Token aus dem Link der Mail Nummer $index, etwa für /invite/ oder /password/reset/. */
    protected function mailToken(string $pathPrefix, int $index = 0): string
    {
        $text = $this->mailText($index);
        if (preg_match('~'.preg_quote($pathPrefix, '~').'([a-f0-9]{64})~', $text, $m) !== 1) {
            self::fail(sprintf('Die Mail enthält keinen Link mit %s.', $pathPrefix));
        }

        return $m[1];
    }

    /**
     * Liest einen Datensatz neu. Jede Anfrage beginnt mit leerem EntityManager; was der Test vorher angelegt hat, kennt
     * er danach nicht mehr und kann es nicht weiter verknüpfen.
     *
     * @template T of Station|User
     *
     * @param T $entity
     *
     * @return T
     */
    protected function fresh(Station|User $entity): Station|User
    {
        $found = $this->em()->find($entity::class, $entity->id());
        self::assertInstanceOf($entity::class, $found);

        return $found;
    }

    /** Erledigt, was in der Warteschlange „async“ liegt, so wie es der Worker tut. Gibt die Zahl der Nachrichten zurück. */
    protected function runQueue(): int
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $envelopes = [...$transport->get()];
        foreach ($envelopes as $envelope) {
            $this->service(MessageBusInterface::class)->dispatch($envelope->with(new ReceivedStamp('async')));
            $transport->ack($envelope);
        }

        return \count($envelopes);
    }

    protected function responseStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    protected function assertStatus(int $expected, string $why = ''): void
    {
        self::assertSame($expected, $this->responseStatus(), trim($why.' '.(string) $this->client->getResponse()->getContent()));
    }
}
