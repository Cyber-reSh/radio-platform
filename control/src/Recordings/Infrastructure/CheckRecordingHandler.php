<?php

declare(strict_types=1);

namespace App\Recordings\Infrastructure;

use App\Recordings\Application\RecordingCheck;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class CheckRecordingHandler
{
    public function __construct(private RecordingCheck $check)
    {
    }

    public function __invoke(CheckRecordingMessage $message): void
    {
        $this->check->run();
    }
}
