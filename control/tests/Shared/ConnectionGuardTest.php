<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Shared\Infrastructure\ConnectionGuard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Im Worker-Betrieb bleibt die Verbindung zur Datenbank zwischen den Anfragen offen. Der Wächter räumt sie vor jeder
 * Anfrage auf. Die Tests nutzen eigene Verbindungen zur echten Datenbank, an der Transaktion der Testumgebung vorbei.
 */
final class ConnectionGuardTest extends KernelTestCase
{
    /** @var list<Connection> */
    private array $connections = [];

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        $this->connections = [];
        parent::tearDown();
    }

    public function testClosesAConnectionTheServerDropped(): void
    {
        $connection = $this->connection();
        $this->terminate($connection);
        // Der Abriss fällt am Treiber vorbei auf (etwa bei einem Massenimport direkt über PDO): Doctrine hält die
        // Verbindung weiter für offen, und jede weitere Anfrage dieses Workers schlüge fehl.
        $native = $connection->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        try {
            $native->query('SELECT 1');
            self::fail('Die abgerissene Verbindung hätte die Abfrage ablehnen müssen.');
        } catch (\PDOException) {
        }
        self::assertTrue($connection->isConnected());

        // Ohne Prüfung nach Ruhezeit: Der Wächter erkennt den Abriss am Zustand, den der Treiber meldet.
        $this->guard($connection, 0)->check();

        self::assertFalse($connection->isConnected());
        self::assertSame(1, (int) $connection->fetchOne('SELECT 1'));
    }

    public function testChecksAnIdleConnectionBeforeTheNextRequest(): void
    {
        $connection = $this->connection();
        $clock = new MockClock('2026-12-22 10:00:00');
        $guard = $this->guard($connection, 5, $clock);
        $guard->check();
        $this->terminate($connection);

        // Kurz nach der letzten Anfrage fragt der Wächter die Datenbank nicht: Die Verbindung gilt als frisch.
        $clock->sleep(2);
        $guard->check();
        self::assertTrue($connection->isConnected());

        // Nach der Ruhezeit prüft er sie und schließt die tote Verbindung; die Anfrage selbst läuft ohne Fehler.
        $clock->sleep(5);
        $guard->check();
        self::assertFalse($connection->isConnected());
        self::assertSame(1, (int) $connection->fetchOne('SELECT 1'));
    }

    public function testIdleCheckCanBeSwitchedOff(): void
    {
        $connection = $this->connection();
        $clock = new MockClock('2026-12-22 10:00:00');
        $guard = $this->guard($connection, 0, $clock);
        $guard->check();
        $this->terminate($connection);

        $clock->sleep(3600);
        $guard->check();

        self::assertTrue($connection->isConnected());
    }

    public function testRollsBackATransactionLeftOpen(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('CREATE TEMPORARY TABLE guard_probe (id int)');
        $connection->beginTransaction();
        $connection->executeStatement('INSERT INTO guard_probe VALUES (1)');
        try {
            // Der Fehler lässt die Transaktion in PostgreSQL abgebrochen zurück.
            $connection->executeStatement('SELECT 1 / 0');
        } catch (DbalException) {
        }

        $this->guard($connection)->check();

        self::assertFalse($connection->isTransactionActive());
        self::assertTrue($connection->isConnected());
        self::assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM guard_probe'));
    }

    public function testLeavesAHealthyConnectionOpen(): void
    {
        $connection = $this->connection();
        $pid = $connection->fetchOne('SELECT pg_backend_pid()');

        $this->guard($connection)->check();

        self::assertTrue($connection->isConnected());
        self::assertSame($pid, $connection->fetchOne('SELECT pg_backend_pid()'));
    }

    public function testDoesNotConnectByItself(): void
    {
        $connection = DriverManager::getConnection($this->params());
        $this->connections[] = $connection;

        $this->guard($connection)->check();

        self::assertFalse($connection->isConnected());
    }

    public function testRejectsAnIdleTimeOutOfRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DATABASE_IDLE_CHECK_SECONDS muss eine ganze Zahl von 0 bis 3600 sein, ist aber „-1“.');

        new ConnectionGuard($this->connection(), new NullLogger(), new MockClock(), '-1');
    }

    public function testRunsBeforeAnythingElseTouchesTheDatabase(): void
    {
        self::bootKernel();
        $owners = [];
        foreach (self::getContainer()->get('event_dispatcher')->getListeners(KernelEvents::REQUEST) as $listener) {
            $owners[] = is_array($listener) && is_object($listener[0]) ? $listener[0]::class : 'closure';
        }
        $guard = array_search(ConnectionGuard::class, $owners, true);

        self::assertNotFalse($guard, 'Der Wächter hängt nicht an kernel.request.');
        // Sitzung, Anmeldung und Routen folgen danach; sie alle können die Datenbank fragen.
        foreach (['Symfony\\Component\\HttpKernel\\EventListener\\RouterListener', 'Symfony\\Component\\HttpKernel\\EventListener\\SessionListener'] as $later) {
            $position = array_search($later, $owners, true);
            self::assertNotFalse($position, $later.' hängt nicht an kernel.request.');
            self::assertLessThan($position, $guard);
        }
    }

    private function guard(Connection $connection, int $idleSeconds = 2, ?MockClock $clock = null): ConnectionGuard
    {
        return new ConnectionGuard($connection, new NullLogger(), $clock ?? new MockClock(), (string) $idleSeconds);
    }

    private function connection(): Connection
    {
        $connection = DriverManager::getConnection($this->params());
        $connection->fetchOne('SELECT 1');
        $this->connections[] = $connection;

        return $connection;
    }

    /** Beendet die Verbindung auf dem Server, wie es ein Neustart der Datenbank täte. */
    private function terminate(Connection $connection): void
    {
        $pid = (int) $connection->fetchOne('SELECT pg_backend_pid()');
        $other = DriverManager::getConnection($this->params());
        $this->connections[] = $other;
        self::assertTrue((bool) $other->fetchOne('SELECT pg_terminate_backend(?)', [$pid]));
        // Der Server beendet die Sitzung kurz nach dem Signal.
        for ($i = 0; $i < 50; ++$i) {
            if ((int) $other->fetchOne('SELECT count(*) FROM pg_stat_activity WHERE pid = ?', [$pid]) === 0) {
                return;
            }
            usleep(100_000);
        }
        self::fail('Die Verbindung wurde auf dem Server nicht beendet.');
    }

    /** @return array<string, mixed> */
    private function params(): array
    {
        self::bootKernel();
        $params = self::getContainer()->get(Connection::class)->getParams();

        return array_intersect_key($params, array_flip(['driver', 'host', 'port', 'user', 'password', 'dbname', 'charset']));
    }
}
