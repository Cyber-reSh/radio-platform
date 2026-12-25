<?php

declare(strict_types=1);

namespace App\Edges\Infrastructure;

/** Takt des Schedulers: schreibt die Knotengruppen erneut nach Consul, damit Einstellungen und ein leerer Consul nachziehen. */
final readonly class SyncNodeGroupsMessage
{
}
