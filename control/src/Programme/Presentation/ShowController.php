<?php

declare(strict_types=1);

namespace App\Programme\Presentation;

use App\Accounts\Domain\User;
use App\Programme\Application\ShowOccurrence;
use App\Programme\Application\ShowSchedule;
use App\Programme\Domain\Show;
use App\Programme\Domain\ShowException;
use App\Programme\Domain\ShowSlot;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Presentation\JsonInput;
use App\Stations\Application\StationAccess;
use App\Stations\Domain\Station;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Sendeplan eines Senders: Sendungen mit regelmäßigen Sendezeiten und einzelnen Ausnahmen. Ansehen darf das Team,
 * ändern der Sender-Admin.
 */
final readonly class ShowController
{
    public function __construct(
        private EntityManagerInterface $em,
        private StationAccess $access,
        private ShowSchedule $schedule,
        private AuditRecorder $audit,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/stations/{slug}/shows', name: 'api_shows_list', methods: ['GET'])]
    public function list(string $slug): JsonResponse
    {
        $station = $this->access->view($slug);

        return new JsonResponse(['shows' => array_map(static fn (Show $s): array => $s->toArray(), $this->schedule->shows($station->id()->toRfc4122()))]);
    }

    #[Route('/api/stations/{slug}/programme', name: 'api_programme', methods: ['GET'])]
    public function programme(string $slug, Request $request): JsonResponse
    {
        $station = $this->access->view($slug);
        $zone = new \DateTimeZone(date_default_timezone_get());
        $from = self::date($request->query->getString('from'), 'from') ?? $this->clock->now()->setTimezone($zone)->modify('monday this week')->setTime(0, 0);
        $to = (self::date($request->query->getString('to'), 'to') ?? $from->modify('+6 days'))->modify('+1 day');
        if ($to <= $from) {
            throw ApiException::invalid('Das Ende des Zeitraums liegt vor seinem Beginn. Tausch „von“ und „bis“.', ['to' => 'Muss am oder nach dem Beginn liegen.']);
        }
        $max = $this->settings->int('stats.max_query_days');
        if ((int) $from->diff($to)->days > $max) {
            throw ApiException::invalid(\sprintf('Der Sendeplan lässt sich für höchstens %d Tage auf einmal zeigen (Einstellung „stats.max_query_days“). Wähle einen kürzeren Zeitraum.', $max), ['from' => 'Zeitraum zu lang.']);
        }

        return new JsonResponse([
            'from' => $from->format('Y-m-d'),
            'to' => $to->modify('-1 day')->format('Y-m-d'),
            'occurrences' => array_map(static fn (ShowOccurrence $o): array => [
                'show_id' => $o->showId,
                'show' => $o->name,
                'start' => $o->start->format(\DATE_ATOM),
                'end' => $o->end->format(\DATE_ATOM),
            ], $this->schedule->occurrences($station->id()->toRfc4122(), $from, $to)),
        ]);
    }

    #[Route('/api/stations/{slug}/shows', name: 'api_shows_create', methods: ['POST'])]
    public function create(string $slug, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $max = $this->settings->int('programme.max_shows');
        if (\count($this->schedule->shows($station->id()->toRfc4122())) >= $max) {
            throw ApiException::conflict('too_many_shows', \sprintf('Der Sendeplan hat schon %d Sendungen, mehr sind nicht möglich (Einstellung „programme.max_shows“). Lösch eine alte Sendung oder frag den Betrieb.', $max));
        }
        $input = JsonInput::of($request);
        $show = new Show($station, $input->requiredString('name', 'Name', 120), $input->string('description', 'Beschreibung', false, 2000, 0, true), $this->clock->now());
        $show->replaceSlots($this->slots($show, $input));
        $this->em->persist($show);
        $this->audit->record($user, 'programme.show_created', 'show', $show->id()->toRfc4122(), $show->toArray() + ['station' => $station->slug()]);
        $this->em->flush();

        return new JsonResponse($show->toArray(), 201);
    }

    #[Route('/api/stations/{slug}/shows/{id}', name: 'api_shows_update', methods: ['PUT'])]
    public function update(string $slug, string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $show = $this->show($station, $id);
        $input = JsonInput::of($request);
        $show->rename($input->requiredString('name', 'Name', 120), $input->string('description', 'Beschreibung', false, 2000, 0, true));
        $show->replaceSlots($this->slots($show, $input));
        $this->audit->record($user, 'programme.show_updated', 'show', $show->id()->toRfc4122(), $show->toArray() + ['station' => $station->slug()]);
        $this->em->flush();

        return new JsonResponse($show->toArray());
    }

    #[Route('/api/stations/{slug}/shows/{id}', name: 'api_shows_delete', methods: ['DELETE'])]
    public function delete(string $slug, string $id, #[CurrentUser] User $user): Response
    {
        $station = $this->access->manage($slug);
        $show = $this->show($station, $id);
        $this->audit->record($user, 'programme.show_deleted', 'show', $show->id()->toRfc4122(), ['name' => $show->name(), 'station' => $station->slug()]);
        $this->em->remove($show);
        $this->em->flush();

        return new Response(null, 204);
    }

    #[Route('/api/stations/{slug}/shows/{id}/exceptions', name: 'api_show_exceptions_create', methods: ['POST'])]
    public function addException(string $slug, string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        $show = $this->show($station, $id);
        $input = JsonInput::of($request);
        $cancelled = self::date((string) $input->string('cancelled_date', 'Ausfallender Tag', false, 10), 'cancelled_date');
        $start = self::moment($input->string('start', 'Beginn', false, 40), 'start');
        $end = self::moment($input->string('end', 'Ende', false, 40), 'end');
        try {
            $exception = new ShowException($show, $cancelled, $start, $end, $input->string('note', 'Notiz', false, 200));
        } catch (\InvalidArgumentException $e) {
            throw ApiException::invalid($e->getMessage());
        }
        $show->addException($exception);
        $this->audit->record($user, 'programme.exception_added', 'show', $show->id()->toRfc4122(), $exception->toArray() + ['station' => $station->slug()]);
        $this->em->flush();

        return new JsonResponse($show->toArray(), 201);
    }

    #[Route('/api/stations/{slug}/shows/{id}/exceptions/{exceptionId}', name: 'api_show_exceptions_delete', methods: ['DELETE'])]
    public function removeException(string $slug, string $id, string $exceptionId, #[CurrentUser] User $user): Response
    {
        $station = $this->access->manage($slug);
        $show = $this->show($station, $id);
        foreach ($show->exceptions() as $exception) {
            if ($exception->id()->toRfc4122() === $exceptionId) {
                $this->audit->record($user, 'programme.exception_removed', 'show', $show->id()->toRfc4122(), $exception->toArray() + ['station' => $station->slug()]);
                $show->removeException($exception);
                $this->em->flush();

                return new Response(null, 204);
            }
        }

        throw ApiException::notFound('Diese Ausnahme gibt es bei der Sendung nicht mehr. Lade den Sendeplan neu.');
    }

    private function show(Station $station, string $id): Show
    {
        $show = Uuid::isValid($id) ? $this->em->find(Show::class, Uuid::fromString($id)) : null;
        if (!$show instanceof Show || !$show->station()->id()->equals($station->id())) {
            throw ApiException::notFound('Diese Sendung gibt es bei diesem Sender nicht. Lade den Sendeplan neu.');
        }

        return $show;
    }

    /** @return list<ShowSlot> */
    private function slots(Show $show, JsonInput $input): array
    {
        $raw = $input->raw('slots') ?? [];
        if (!\is_array($raw) || !array_is_list($raw)) {
            throw ApiException::invalid('„Sendezeiten“ muss eine Liste sein, etwa [{"weekday": 1, "start": "06:00", "end": "10:00"}].', ['slots' => 'Liste erwartet.']);
        }
        $max = $this->settings->int('programme.max_slots_per_show');
        if (\count($raw) > $max) {
            throw ApiException::invalid(\sprintf('Eine Sendung hat höchstens %d Sendezeiten (Einstellung „programme.max_slots_per_show“).', $max), ['slots' => 'Zu viele Sendezeiten.']);
        }
        $slots = [];
        foreach ($raw as $index => $entry) {
            $field = 'slots.'.$index;
            if (!\is_array($entry)) {
                throw ApiException::invalid(\sprintf('Sendezeit %d ist kein Objekt.', $index + 1), [$field => 'Objekt erwartet.']);
            }
            $slot = JsonInput::fromArray($entry);
            try {
                $slots[] = new ShowSlot(
                    $show,
                    (int) $slot->int('weekday', 'Wochentag', true, 1, 7),
                    $slot->requiredString('start', 'Beginn', 5),
                    $slot->requiredString('end', 'Ende', 5),
                    self::date((string) $slot->string('valid_from', 'Gültig ab', false, 10), $field.'.valid_from'),
                    self::date((string) $slot->string('valid_until', 'Gültig bis', false, 10), $field.'.valid_until'),
                );
            } catch (\InvalidArgumentException $e) {
                throw ApiException::invalid(\sprintf('Sendezeit %d: %s', $index + 1, $e->getMessage()), [$field => $e->getMessage()]);
            }
        }

        return $slots;
    }

    private static function date(string $value, string $field): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone(date_default_timezone_get()));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw ApiException::invalid(\sprintf('„%s“ ist kein gültiges Datum. Gib das Datum als JJJJ-MM-TT an, etwa 2026-12-01.', $value), [$field => 'Datum als JJJJ-MM-TT.']);
        }

        return $date;
    }

    private static function moment(?string $value, string $field): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value, new \DateTimeZone(date_default_timezone_get()));
        } catch (\Exception) {
            throw ApiException::invalid(\sprintf('„%s“ ist keine gültige Zeit. Gib sie als JJJJ-MM-TTTHH:MM an, etwa 2026-12-24T18:00.', $value), [$field => 'Zeit als JJJJ-MM-TTTHH:MM.']);
        }
    }
}
