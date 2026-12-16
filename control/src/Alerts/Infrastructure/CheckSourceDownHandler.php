<?php

declare(strict_types=1);

namespace App\Alerts\Infrastructure;

use App\Alerts\Application\SourceDownCheck;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class CheckSourceDownHandler
{
    public function __construct(private EntityManagerInterface $em, private SourceDownCheck $check)
    {
    }

    public function __invoke(CheckSourceDownMessage $message): void
    {
        $station = $this->em->find(Station::class, Uuid::fromString($message->stationId));
        if ($station instanceof Station && $station->isEnabled()) {
            $this->check->check($station, new \DateTimeImmutable($message->disconnectedAt));
        }
    }
}
