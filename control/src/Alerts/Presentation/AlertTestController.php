<?php

declare(strict_types=1);

namespace App\Alerts\Presentation;

use App\Accounts\Domain\User;
use App\Alerts\Application\SourceDownCheck;
use App\Shared\Application\ApiException;
use App\Shared\Application\AuditRecorder;
use App\Shared\Mail\SpamFolderNotice;
use App\Stations\Application\StationAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class AlertTestController
{
    public function __construct(private StationAccess $access, private SourceDownCheck $alerts, private AuditRecorder $audit)
    {
    }

    #[Route('/api/stations/{slug}/alerts/test', name: 'api_stations_alerts_test', methods: ['POST'])]
    public function __invoke(string $slug, #[CurrentUser] User $user): JsonResponse
    {
        $station = $this->access->manage($slug);
        if ($this->alerts->recipients($station) === []) {
            throw ApiException::invalid('Für diesen Sender gibt es keine Alarm-Kontakte und keinen Sender-Admin. Trag unter „Kontakte für Alarme“ mindestens eine Adresse ein und speichere.');
        }
        $sent = $this->alerts->sendTest($station);
        if ($sent === []) {
            throw new ApiException(503, 'mail_failed', 'Die Testmail ließ sich nicht verschicken. Versuch es später noch einmal; bleibt der Fehler, frag den Betreiber nach dem Mailversand.');
        }
        $this->audit->record($user, 'station.alert_test_sent', 'station', $station->slug(), ['recipients' => \count($sent)]);

        return new JsonResponse(['message' => SpamFolderNotice::append(\sprintf('Wir haben eine Testmail an %s geschickt.', implode(', ', $sent)))], 202);
    }
}
