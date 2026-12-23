<?php

declare(strict_types=1);

namespace App\Stations\Presentation;

use App\Accounts\Domain\User;
use App\Encoder\Domain\Mp3Bitrates;
use App\Encoder\Domain\RelayOutput;
use App\Live\Application\LivePoller;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;
use App\Stations\Domain\StreamTemplate;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class StreamTemplateController
{
    private const SAMPLERATES = [22050, 32000, 44100, 48000];

    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private AuditRecorder $audit,
        private ClockInterface $clock,
        private LivePoller $poller,
    ) {
    }

    #[Route('/api/stream-templates', name: 'api_templates_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        /** @var list<StreamTemplate> $templates */
        $templates = $this->em->getRepository(StreamTemplate::class)->findBy([], ['sort' => 'ASC']);

        $bitrates = [];
        foreach (self::SAMPLERATES as $samplerate) {
            $bitrates[$samplerate] = Mp3Bitrates::forSamplerate($samplerate);
        }

        return new JsonResponse(['templates' => array_map(static fn (StreamTemplate $t) => $t->toArray(), $templates), 'mp3_bitrates' => $bitrates]);
    }

    #[Route('/api/stream-templates', name: 'api_templates_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->requireOperator();
        $input = JsonInput::of($request);
        $slug = mb_strtolower($input->requiredString('slug', 'Kürzel', 40));
        if (!preg_match(Station::SLUG_PATTERN, $slug)) {
            throw ApiException::invalid('Das Kürzel darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten.', ['slug' => 'Nur a-z, 0-9 und Bindestrich.']);
        }
        if ($this->em->getRepository(StreamTemplate::class)->findOneBy(['slug' => $slug]) !== null) {
            throw ApiException::conflict('slug_taken', sprintf('Ein Stream-Format mit dem Adresskürzel „%s“ gibt es schon. Wähle ein anderes Kürzel.', $slug));
        }
        $template = new StreamTemplate($slug, 'neu', 'mp3', null, 128);
        $this->apply($template, $input);
        $this->em->persist($template);
        if ($input->bool('add_to_existing_stations', 'Bei bestehenden Sendern ergänzen')) {
            /** @var list<Station> $stations */
            $stations = $this->em->getRepository(Station::class)->findAll();
            foreach ($stations as $station) {
                $station->addStream(new StationStream($station, $template));
                $station->touch($this->clock->now());
            }
        }
        $this->audit->record($user, 'stream_template.created', 'stream_template', $slug, $template->toArray());
        $this->em->flush();

        return new JsonResponse($template->toArray(), 201);
    }

    #[Route('/api/stream-templates/{slug}', name: 'api_templates_update', methods: ['PATCH'])]
    public function update(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->requireOperator();
        $template = $this->em->getRepository(StreamTemplate::class)->findOneBy(['slug' => $slug]);
        if ($template === null) {
            throw ApiException::notFound(sprintf('Das Stream-Format „%s“ gibt es nicht. Lade die Liste der Formate neu.', $slug));
        }
        $this->apply($template, JsonInput::of($request));
        // Skripte aller Sender ändern sich mit der Vorlage.
        $this->em->createQuery('UPDATE '.Station::class.' s SET s.updatedAt = :now')->setParameter('now', $this->clock->now())->execute();
        $this->audit->record($user, 'stream_template.updated', 'stream_template', $slug, $template->toArray());
        $this->em->flush();

        return new JsonResponse($template->toArray());
    }

    /**
     * Sender, deren Encoder eine Änderung an der Vorlage neu startet, mit den Hörern, die gerade verbunden sind.
     * Die Oberfläche nennt die Zahlen, bevor sie speichert.
     */
    #[Route('/api/stream-templates/{slug}/impact', name: 'api_templates_impact', methods: ['GET'])]
    public function impact(string $slug): JsonResponse
    {
        $this->access->requireOperator();
        $template = $this->em->getRepository(StreamTemplate::class)->findOneBy(['slug' => $slug]);
        if ($template === null) {
            throw ApiException::notFound(sprintf('Das Stream-Format „%s“ gibt es nicht. Lade die Liste der Formate neu.', $slug));
        }

        /** @var array<string, Station> $affected */
        $affected = [];
        /** @var list<StationStream> $streams */
        $streams = $this->em->getRepository(StationStream::class)->findBy(['template' => $template, 'enabled' => true]);
        /** @var list<RelayOutput> $relays */
        $relays = $this->em->getRepository(RelayOutput::class)->findBy(['template' => $template, 'enabled' => true]);
        foreach ([...$streams, ...$relays] as $output) {
            $station = $output->station();
            if ($station->isEnabled()) {
                $affected[$station->slug()] = $station;
            }
        }
        uasort($affected, static fn (Station $a, Station $b): int => strcmp($a->name(), $b->name()));

        $stations = [];
        $listeners = 0;
        $unknown = 0;
        foreach ($affected as $station) {
            $count = $this->poller->snapshot($station->slug())?->listenersTotal;
            $stations[] = ['slug' => $station->slug(), 'name' => $station->name(), 'listeners' => $count];
            $count === null ? ++$unknown : $listeners += $count;
        }

        return new JsonResponse(['stations' => $stations, 'listeners' => $listeners, 'listeners_unknown' => $unknown], 200, ['Cache-Control' => 'no-store']);
    }

    private function apply(StreamTemplate $template, JsonInput $input): void
    {
        $codec = $input->choice('codec', 'Codec', StreamTemplate::CODECS, false) ?? $template->codec();
        $profile = $codec === 'aac' ? ($input->choice('aac_profile', 'AAC-Profil', StreamTemplate::AAC_PROFILES, false) ?? $template->aacProfile() ?? 'lc') : null;
        $bitrate = $input->int('bitrate', 'Bitrate', false, 16, 320) ?? $template->bitrate();
        $samplerate = $input->int('samplerate', 'Abtastrate', false) ?? $template->samplerate();
        if (!\in_array($samplerate, self::SAMPLERATES, true)) {
            throw ApiException::invalid(sprintf('Die Abtastrate muss einer dieser Werte sein: %s Hz.', implode(', ', self::SAMPLERATES)), ['samplerate' => 'Ungültige Abtastrate.']);
        }
        $channels = $input->int('channels', 'Kanäle', false, 1, 2) ?? $template->channels();
        if ($profile === 'he_v2' && $channels !== 2) {
            throw ApiException::invalid('HE-AAC v2 braucht Stereo (2 Kanäle). Wähle HE-AAC oder AAC-LC für Mono.', ['channels' => 'HE-AAC v2 nur in Stereo.']);
        }
        if ($profile === 'he_v2' && $bitrate > 64) {
            throw ApiException::invalid('HE-AAC v2 ist für niedrige Bitraten gedacht, höchstens 64 kbps. Für mehr nimm HE-AAC oder AAC-LC.', ['bitrate' => 'Höchstens 64 kbps.']);
        }
        $mp3Bitrates = Mp3Bitrates::forSamplerate($samplerate);
        if ($codec === 'mp3' && !\in_array($bitrate, $mp3Bitrates, true)) {
            $last = array_pop($mp3Bitrates);
            throw ApiException::invalid(sprintf('MP3 mit %d Hz gibt es mit %s und %d kbps. Wähle einen dieser Werte.', $samplerate, implode(', ', $mp3Bitrates), $last), ['bitrate' => sprintf('%d kbps gibt es bei MP3 mit %d Hz nicht.', $bitrate, $samplerate)]);
        }
        $passthrough = $input->bool('passthrough_when_source_matches', 'Durchleitung', $template->passthroughWhenSourceMatches());
        if ($passthrough && $codec !== 'mp3') {
            throw ApiException::invalid('Unverändert durchreichen geht nur bei MP3. AAC kodiert die Plattform immer neu, damit das Ersatzprogramm im selben Format läuft.', ['passthrough_when_source_matches' => 'Nur bei MP3.']);
        }
        $template->update(
            $input->string('name', 'Name', false, 80) ?? $template->name(),
            $codec,
            $profile,
            $bitrate,
            $samplerate,
            $channels,
            $passthrough,
            $input->int('sort', 'Reihenfolge', false, 0, 1000) ?? $template->sort(),
            $input->bool('add_to_new_stations', 'Für neue Sender', $template->addToNewStations()),
        );
    }
}
