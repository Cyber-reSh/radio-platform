<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Shared\Infrastructure\SessionStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Die Sitzungen liegen in PostgreSQL. Ihre Verbindung bleibt bestehen und wird je Anfrage wiederverwendet; die Tests
 * laufen gegen die echte Datenbank mit eigenen Verbindungen, an der Transaktion der Testumgebung vorbei.
 */
final class SessionStoreTest extends KernelTestCase
{
    private const SESSION_ID = 'sessionstoretest0000000000000001';

    private ?Connection $observer = null;

    protected function tearDown(): void
    {
        $this->observer()->executeStatement('DELETE FROM sessions WHERE sess_id = ?', [self::SESSION_ID]);
        $this->observer()->close();
        $this->observer = null;
        parent::tearDown();
    }

    public function testReusesTheConnectionAcrossRequests(): void
    {
        $handler = SessionStore::handler($this->url(), '1');

        $first = $this->request($handler, 'eins');
        $second = $this->request($handler, 'zwei');

        self::assertSame($first['backend'], $second['backend']);
        self::assertSame('eins', $second['read']);
    }

    public function testOpensAConnectionPerRequestWhenSwitchedOff(): void
    {
        $handler = SessionStore::handler($this->url(), '0');

        $first = $this->request($handler, 'eins');
        $second = $this->request($handler, 'zwei');

        self::assertNotSame($first['backend'], $second['backend']);
        self::assertSame('eins', $second['read']);
    }

    public function testReplacesAConnectionTheServerDropped(): void
    {
        $handler = SessionStore::handler($this->url(), '1');
        $first = $this->request($handler, 'eins');
        self::assertTrue((bool) $this->observer()->fetchOne('SELECT pg_terminate_backend(?)', [$first['backend']]));
        for ($i = 0; $i < 50 && (int) $this->observer()->fetchOne('SELECT count(*) FROM pg_stat_activity WHERE pid = ?', [$first['backend']]) > 0; ++$i) {
            usleep(100_000);
        }

        // Wie nach einem Neustart der Datenbank: Die nächste Anfrage läuft ohne Fehler auf einer neuen Verbindung.
        $second = $this->request($handler, 'zwei');

        self::assertNotSame($first['backend'], $second['backend']);
        self::assertSame('eins', $second['read']);
    }

    public function testLeavesNoTransactionOpenBetweenRequests(): void
    {
        $handler = SessionStore::handler($this->url(), '1');
        $first = $this->request($handler, 'eins');

        $state = $this->observer()->fetchOne('SELECT state FROM pg_stat_activity WHERE pid = ?', [$first['backend']]);

        self::assertSame('idle', $state);
    }

    public function testAnAbandonedRequestLeavesNoLockBehind(): void
    {
        $handler = SessionStore::handler($this->url(), '1');
        self::assertTrue($handler->open('', 'radio_session'));
        $handler->read(self::SESSION_ID);
        $backend = $this->backend($handler);
        self::assertSame('idle in transaction', $this->observer()->fetchOne('SELECT state FROM pg_stat_activity WHERE pid = ?', [$backend]));

        // Die Anfrage bricht ab, bevor die Sitzung geschlossen wird: Die Verbindung bleibt bestehen, die Sperre fällt.
        unset($handler);

        self::assertSame('idle', $this->observer()->fetchOne('SELECT state FROM pg_stat_activity WHERE pid = ?', [$backend]));
    }

    public function testRejectsAnUnknownSwitchValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SESSION_DB_PERSISTENT muss 1 (Verbindung der Sitzungen bleibt bestehen) oder 0 (neue Verbindung je Anfrage) sein, ist aber „vielleicht“.');

        SessionStore::handler($this->url(), 'vielleicht');
    }

    /**
     * Eine Anfrage: Sitzung öffnen, lesen, schreiben, schließen.
     *
     * @return array{backend: int, read: string}
     */
    private function request(PdoSessionHandler $handler, string $write): array
    {
        self::assertTrue($handler->open('', 'radio_session'));
        $read = $handler->read(self::SESSION_ID);
        self::assertIsString($read);
        $backend = $this->backend($handler);
        self::assertTrue($handler->write(self::SESSION_ID, $write));
        self::assertTrue($handler->close());

        return ['backend' => $backend, 'read' => $read];
    }

    /** Nummer des Datenbankprozesses hinter der Verbindung, die der Speicher gerade nutzt. */
    private function backend(PdoSessionHandler $handler): int
    {
        $pdo = (new \ReflectionProperty(PdoSessionHandler::class, 'pdo'))->getValue($handler);
        self::assertInstanceOf(\PDO::class, $pdo);
        $statement = $pdo->query('SELECT pg_backend_pid()');
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
    }

    private function observer(): Connection
    {
        if ($this->observer === null) {
            self::bootKernel();
            $params = self::getContainer()->get(Connection::class)->getParams();
            $this->observer = DriverManager::getConnection(array_intersect_key($params, array_flip(['driver', 'host', 'port', 'user', 'password', 'dbname', 'charset'])));
        }

        return $this->observer;
    }

    /** Adresse der Testdatenbank in der Form, in der DATABASE_URL sie trägt. */
    private function url(): string
    {
        self::bootKernel();
        $params = self::getContainer()->get(Connection::class)->getParams();

        return sprintf('postgresql://%s:%s@%s:%d/%s?serverVersion=17&charset=utf8', rawurlencode((string) $params['user']), rawurlencode((string) $params['password']), $params['host'], $params['port'], rawurlencode((string) $params['dbname']));
    }
}
