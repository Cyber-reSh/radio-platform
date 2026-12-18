<?php

declare(strict_types=1);

namespace App\Player\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Zwischengespeichertes Ergebnis der Cover-Suche je Titel. url = null heißt: gesucht, nichts gefunden. */
#[ORM\Entity]
#[ORM\Table(name: 'cover_art')]
class CoverArt
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 40)]
        private string $lookupKey,
        #[ORM\Column(length: 1000, nullable: true)]
        private ?string $url,
        #[ORM\Column(length: 20)]
        private string $source,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $lookedUpAt,
    ) {
    }

    public function url(): ?string
    {
        return $this->url;
    }

    public function source(): string
    {
        return $this->source;
    }

    public function lookedUpAt(): \DateTimeImmutable
    {
        return $this->lookedUpAt;
    }

    public function record(?string $url, string $source, \DateTimeImmutable $at): void
    {
        $this->url = $url;
        $this->source = $source;
        $this->lookedUpAt = $at;
    }
}
