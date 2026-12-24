<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Accounts\Domain\User;
use App\Shared\Infrastructure\EntityManagerReset;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** Ein Worker beantwortet viele Anfragen; Datensätze der vorigen dürfen die nächste nicht erreichen (Issue 215). */
final class EntityManagerResetTest extends KernelTestCase
{
    public function testEveryRequestStartsWithoutTheRecordsOfTheLastOne(): void
    {
        $user = $this->user();

        $this->begin(HttpKernelInterface::MAIN_REQUEST);

        self::assertFalse($this->em()->contains($user));
    }

    public function testASubRequestKeepsTheRecordsOfItsRequest(): void
    {
        $user = $this->user();

        $this->begin(HttpKernelInterface::SUB_REQUEST);

        self::assertTrue($this->em()->contains($user));
    }

    public function testAClosedEntityManagerWorksAgainInTheNextRequest(): void
    {
        $this->em()->getConnection();
        $this->em()->close();
        self::assertFalse($this->em()->isOpen());

        $this->begin(HttpKernelInterface::MAIN_REQUEST);

        self::assertTrue($this->em()->isOpen());
        self::assertSame(0, $this->em()->getRepository(User::class)->count(['email' => 'niemand@example.org']));
    }

    private function user(): User
    {
        $user = new User('betrieb@example.org', 'Test Betrieb', true, new \DateTimeImmutable());
        $user->setPasswordHash('x');
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function begin(int $type): void
    {
        $event = new RequestEvent(self::$kernel ?? self::bootKernel(), Request::create('/api/meta'), $type);
        $this->reset()->onRequest($event);
    }

    private function reset(): EntityManagerReset
    {
        $reset = static::getContainer()->get(EntityManagerReset::class);
        self::assertInstanceOf(EntityManagerReset::class, $reset);

        return $reset;
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
