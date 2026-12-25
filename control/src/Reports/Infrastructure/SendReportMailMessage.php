<?php

declare(strict_types=1);

namespace App\Reports\Infrastructure;

/** Verschickt die Mediadaten eines Monats an einen Empfänger. */
final readonly class SendReportMailMessage
{
    public function __construct(public string $mailId)
    {
    }
}
