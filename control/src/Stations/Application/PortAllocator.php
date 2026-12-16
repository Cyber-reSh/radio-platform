<?php

declare(strict_types=1);

namespace App\Stations\Application;

use App\Shared\Application\PlatformConfig;
use Doctrine\DBAL\Connection;

/**
 * Vergibt je Sender einen Port für das Sendeprogramm. Shoutcast-v1-Quellen nutzen den Port darüber (Port+1).
 */
final readonly class PortAllocator
{
    public function __construct(private PlatformConfig $platform, private Connection $connection)
    {
    }

    public function allocate(): int
    {
        /** @var list<int> $used */
        $used = array_map('intval', $this->connection->executeQuery('SELECT harbor_port FROM stations')->fetchFirstColumn());
        for ($port = $this->platform->portRangeStart; $port + 1 <= $this->platform->portRangeEnd; $port += 2) {
            if (!\in_array($port, $used, true)) {
                return $port;
            }
        }

        throw new PortRangeExhausted(sprintf(
            'Alle Ports für Sendeprogramme sind vergeben (Bereich %d-%d). Erweitere ENCODER_PORT_RANGE und rolle neu aus.',
            $this->platform->portRangeStart,
            $this->platform->portRangeEnd,
        ));
    }
}
