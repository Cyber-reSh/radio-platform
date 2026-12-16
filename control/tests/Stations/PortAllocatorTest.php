<?php

declare(strict_types=1);

namespace App\Tests\Stations;

use App\Shared\Application\PlatformConfig;
use App\Stations\Application\PortAllocator;
use App\Stations\Application\PortRangeExhausted;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;

final class PortAllocatorTest extends ApiTestCase
{
    public function testPortRangeFromEnvironmentIsRespected(): void
    {
        $config = new PlatformConfig('d', 'stream.d', 'app.d', 'ingest.d', 'https://origin.d', 'http://i', 'http://e', '9000-9003', '', '', 'var/f', '/tmp');
        $allocator = new PortAllocator($config, $this->service(Connection::class));
        self::assertSame(9000, $allocator->allocate());
        $this->em()->persist(new Station('a', 'A', 9000, new \DateTimeImmutable()));
        $this->em()->flush();
        self::assertSame(9002, $allocator->allocate());
        $this->em()->persist(new Station('b', 'B', 9002, new \DateTimeImmutable()));
        $this->em()->flush();
        $this->expectException(PortRangeExhausted::class);
        $this->expectExceptionMessage('Erweitere ENCODER_PORT_RANGE');
        $allocator->allocate();
    }

    public function testInvalidRangeIsExplained(): void
    {
        $this->expectExceptionMessage('ENCODER_PORT_RANGE „8300-8100“ ist ungültig');
        new PlatformConfig('d', 'stream.d', 'app.d', 'ingest.d', 'https://origin.d', 'http://i', 'http://e', '8300-8100', '', '', 'var/f', '/tmp');
    }
}
