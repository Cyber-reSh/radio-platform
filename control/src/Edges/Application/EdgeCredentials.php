<?php

declare(strict_types=1);

namespace App\Edges\Application;

use App\Edges\Domain\EdgeNode;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Zugangsdaten eines Edge-Servers: ein Token für control (Zugriffsprotokoll, Zertifikat) und ein Passwort für den
 * Abruf der Streams vom Origin. Gespeichert sind nur Prüfsummen; die Werte gehen einmal an eas und von dort in die
 * Startdaten des Servers.
 */
final readonly class EdgeCredentials
{
    private const TOKEN_BYTES = 32;
    private const RELAY_PASSWORD_BYTES = 24;

    public function __construct(
        private EntityManagerInterface $em,
        private NodeGroups $groups,
        private EdgeDeployment $deployment,
        private AuditRecorder $audit,
        private ClockInterface $clock,
    ) {
    }

    /** @return array<string, string> Werte für die Startdaten des Servers */
    public function issue(string $hostname, string $group): array
    {
        $this->assertHostname($hostname);
        if ($this->groups->find($group) === null) {
            throw new ApiException(422, 'group_unknown', \sprintf('Die Knotengruppe „%s“ gibt es in control nicht. Lege sie unter „Edge-Server“ an oder entferne sie aus Consul.', $group));
        }
        $token = bin2hex(random_bytes(self::TOKEN_BYTES));
        $relayPassword = bin2hex(random_bytes(self::RELAY_PASSWORD_BYTES));
        $now = $this->clock->now();
        $node = $this->find($hostname);
        if ($node === null) {
            $node = new EdgeNode($hostname, $group, $now);
            $this->em->persist($node);
        }
        $node->issueCredentials($group, hash('sha256', $token), hash('sha256', $relayPassword), $now);
        $this->audit->record(null, 'edge.credentials_issued', 'edge', $hostname, ['group' => $group]);
        $this->em->flush();

        return ['CONTROL_URL' => $this->deployment->controlUrl, 'EDGE_TOKEN' => $token, 'RELAY_PASSWORD' => $relayPassword];
    }

    /** Löscht die Zugangsdaten. Liefert false, wenn control den Server nicht kennt. */
    public function revoke(string $hostname): bool
    {
        $this->assertHostname($hostname);
        $node = $this->find($hostname);
        if ($node === null) {
            return false;
        }
        if ($node->revokeCredentials($this->clock->now())) {
            $this->audit->record(null, 'edge.credentials_revoked', 'edge', $hostname);
            $this->em->flush();
        }

        return true;
    }

    /** Name des Edge-Servers, zu dem das Token gehört, sonst null. */
    public function hostnameForToken(string $token): ?string
    {
        if (\strlen($token) !== self::TOKEN_BYTES * 2 || !ctype_xdigit($token)) {
            return null;
        }
        $hostname = $this->em->getConnection()->fetchOne('SELECT hostname FROM edge_nodes WHERE token_hash = ?', [hash('sha256', $token)]);

        return \is_string($hostname) ? $hostname : null;
    }

    /** Name des Edge-Servers, wenn Name und Relay-Passwort zusammengehören, sonst null. */
    public function hostnameForRelay(string $hostname, string $password): ?string
    {
        if (preg_match(EdgeNode::HOSTNAME_PATTERN, $hostname) !== 1 || \strlen($password) !== self::RELAY_PASSWORD_BYTES * 2 || !ctype_xdigit($password)) {
            return null;
        }
        $stored = $this->em->getConnection()->fetchOne('SELECT relay_password_hash FROM edge_nodes WHERE hostname = ?', [$hostname]);

        return \is_string($stored) && hash_equals($stored, hash('sha256', $password)) ? $hostname : null;
    }

    private function find(string $hostname): ?EdgeNode
    {
        return $this->em->getRepository(EdgeNode::class)->findOneBy(['hostname' => $hostname]);
    }

    private function assertHostname(string $hostname): void
    {
        if (preg_match(EdgeNode::HOSTNAME_PATTERN, $hostname) !== 1) {
            throw ApiException::invalid('Der Name des Servers darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten, höchstens 63 Zeichen, etwa edge-nord-a1b2c3d4. Prüfe EAS_EDGE_NAME_PREFIX und den Namen der Gruppe.');
        }
    }
}
