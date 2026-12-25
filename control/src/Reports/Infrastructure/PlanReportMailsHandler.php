<?php

declare(strict_types=1);

namespace App\Reports\Infrastructure;

use App\Reports\Application\ReportMailPlanner;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PlanReportMailsHandler
{
    public function __construct(private ReportMailPlanner $planner)
    {
    }

    public function __invoke(PlanReportMailsMessage $message): int
    {
        return $this->planner->run();
    }
}
