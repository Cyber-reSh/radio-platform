<?php

declare(strict_types=1);

namespace App\Encoder\Domain;

use App\Stations\Domain\Station;
use App\Stations\Domain\StreamTemplate;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Weitergabe eines Streams an einen fremden Icecast- oder Shoutcast-Server.
 */
#[ORM\Entity]
#[ORM\Table(name: 'relay_outputs')]
class RelayOutput
{
    public const PROTOCOLS = ['icecast', 'shoutcast'];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column]
    private bool $enabled = true;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Station::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Station $station,
        #[ORM\ManyToOne(targetEntity: StreamTemplate::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private StreamTemplate $template,
        #[ORM\Column(length: 10)]
        private string $protocol,
        #[ORM\Column(length: 255)]
        private string $host,
        #[ORM\Column]
        private int $port,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $mount,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $username,
        #[ORM\Column(type: 'text')]
        private string $passwordEncrypted,
        #[ORM\Column(length: 120, nullable: true)]
        private ?string $label = null,
    ) {
        $this->id = Uuid::v7();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function station(): Station
    {
        return $this->station;
    }

    public function template(): StreamTemplate
    {
        return $this->template;
    }

    public function protocol(): string
    {
        return $this->protocol;
    }

    public function host(): string
    {
        return $this->host;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function mount(): ?string
    {
        return $this->mount;
    }

    public function username(): ?string
    {
        return $this->username;
    }

    public function passwordEncrypted(): string
    {
        return $this->passwordEncrypted;
    }

    public function label(): ?string
    {
        return $this->label;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function update(StreamTemplate $template, string $protocol, string $host, int $port, ?string $mount, ?string $username, ?string $passwordEncrypted, ?string $label): void
    {
        $this->template = $template;
        $this->protocol = $protocol;
        $this->host = $host;
        $this->port = $port;
        $this->mount = $mount;
        $this->username = $username;
        if ($passwordEncrypted !== null) {
            $this->passwordEncrypted = $passwordEncrypted;
        }
        $this->label = $label;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'stream' => $this->template->slug(),
            'protocol' => $this->protocol,
            'host' => $this->host,
            'port' => $this->port,
            'mount' => $this->mount,
            'username' => $this->username,
            'label' => $this->label,
            'enabled' => $this->enabled,
        ];
    }
}
