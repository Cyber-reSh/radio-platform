<?php

declare(strict_types=1);

namespace App\Retention\Infrastructure;

use App\Retention\Application\DataRetention;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class CleanUpHandler
{
    public function __construct(private DataRetention $retention)
    {
    }

    public function __invoke(CleanUpMessage $message): void
    {
        $this->retention->run();
    }
}
