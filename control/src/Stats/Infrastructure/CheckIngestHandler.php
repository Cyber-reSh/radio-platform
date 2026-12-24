<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use App\Stats\Application\IngestCheck;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class CheckIngestHandler
{
    public function __construct(private IngestCheck $check)
    {
    }

    public function __invoke(CheckIngestMessage $message): void
    {
        $this->check->run();
    }
}
