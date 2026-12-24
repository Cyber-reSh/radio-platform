<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure;

use App\Accounts\Application\PasswordResetLinks;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SendPasswordResetHandler
{
    public function __construct(private PasswordResetLinks $links)
    {
    }

    public function __invoke(SendPasswordResetMessage $message): void
    {
        $this->links->send($message->email);
    }
}
