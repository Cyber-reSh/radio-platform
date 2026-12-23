<?php

declare(strict_types=1);

namespace App\Backup\Infrastructure;

use App\Backup\Application\BackupCheck;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class CheckBackupHandler
{
    public function __construct(private BackupCheck $check)
    {
    }

    public function __invoke(CheckBackupMessage $message): void
    {
        $this->check->run();
    }
}
