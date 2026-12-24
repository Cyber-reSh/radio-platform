<?php

declare(strict_types=1);

namespace App\Alerts\Infrastructure;

use App\Alerts\Application\SourceDownCheck;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class CheckSilenceHandler
{
    public function __construct(private EntityManagerInterface $em, private SourceDownCheck $check, private MessageBusInterface $bus)
    {
    }

    public function __invoke(CheckSilenceMessage $message): void
    {
        $station = $this->em->find(Station::class, Uuid::fromString($message->stationId));
        if (!$station instanceof Station || !$station->isEnabled()) {
            return;
        }
        $next = $this->check->checkSilence($station, new \DateTimeImmutable($message->reportedAt));
        if ($next !== null) {
            $this->bus->dispatch($message, [new DelayStamp($next * 1000)]);
        }
    }
}
