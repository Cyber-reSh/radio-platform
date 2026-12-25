<?php

declare(strict_types=1);

namespace App\Edges\Infrastructure;

use App\Edges\Application\NodeGroupSync;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SyncNodeGroupsHandler
{
    public function __construct(private NodeGroupSync $sync)
    {
    }

    public function __invoke(SyncNodeGroupsMessage $message): void
    {
        $this->sync->sync();
    }
}
