<?php

declare(strict_types=1);

namespace App\Stations\Domain;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'stream_templates')]
#[ORM\UniqueConstraint(name: 'stream_templates_slug_key', columns: ['slug'])]
class StreamTemplate
{
    public const CODECS = ['aac', 'mp3'];
    public const AAC_PROFILES = ['lc', 'he', 'he_v2'];
    public const AAC_PROFILE_LABELS = ['lc' => 'AAC-LC', 'he' => 'HE-AAC', 'he_v2' => 'HE-AAC v2'];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\Column(length: 40)]
        private string $slug,
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 10)]
        private string $codec,
        #[ORM\Column(length: 10, nullable: true)]
        private ?string $aacProfile,
        #[ORM\Column]
        private int $bitrate,
        #[ORM\Column]
        private int $samplerate = 44100,
        #[ORM\Column]
        private int $channels = 2,
        #[ORM\Column]
        private bool $passthroughWhenSourceMatches = false,
        #[ORM\Column]
        private int $sort = 0,
        #[ORM\Column]
        private bool $addToNewStations = true,
    ) {
        $this->id = Uuid::v7();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function slug(): string
    {
        return $this->slug;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function codec(): string
    {
        return $this->codec;
    }

    public function aacProfile(): ?string
    {
        return $this->aacProfile;
    }

    public function bitrate(): int
    {
        return $this->bitrate;
    }

    public function samplerate(): int
    {
        return $this->samplerate;
    }

    public function channels(): int
    {
        return $this->channels;
    }

    public function passthroughWhenSourceMatches(): bool
    {
        return $this->passthroughWhenSourceMatches;
    }

    public function sort(): int
    {
        return $this->sort;
    }

    public function addToNewStations(): bool
    {
        return $this->addToNewStations;
    }

    public function update(string $name, string $codec, ?string $aacProfile, int $bitrate, int $samplerate, int $channels, bool $passthrough, int $sort, bool $addToNewStations): void
    {
        $this->name = $name;
        $this->codec = $codec;
        $this->aacProfile = $codec === 'aac' ? $aacProfile : null;
        $this->bitrate = $bitrate;
        $this->samplerate = $samplerate;
        $this->channels = $channels;
        $this->passthroughWhenSourceMatches = $passthrough;
        $this->sort = $sort;
        $this->addToNewStations = $addToNewStations;
    }

    public function contentType(): string
    {
        return $this->codec === 'mp3' ? 'audio/mpeg' : 'audio/aac';
    }

    public function formatLabel(): string
    {
        $codec = $this->codec === 'mp3' ? 'MP3' : (self::AAC_PROFILE_LABELS[$this->aacProfile ?? 'lc'] ?? 'AAC');

        return sprintf('%s %d kbps', $codec, $this->bitrate);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'slug' => $this->slug,
            'name' => $this->name,
            'codec' => $this->codec,
            'aac_profile' => $this->aacProfile,
            'bitrate' => $this->bitrate,
            'samplerate' => $this->samplerate,
            'channels' => $this->channels,
            'passthrough_when_source_matches' => $this->passthroughWhenSourceMatches,
            'sort' => $this->sort,
            'add_to_new_stations' => $this->addToNewStations,
            'format_label' => $this->formatLabel(),
        ];
    }
}
