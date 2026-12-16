<?php

declare(strict_types=1);

namespace App\Sound\Application;

use App\Shared\Application\ApiException;

/**
 * Der encoder-agent hat nicht oder mit einem Fehler geantwortet. Die Meldung richtet sich an die Oberfläche.
 */
final class SoundAgentException extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    /** Die Ursache aus der Verbindung steht im Log für Betreiber; die Meldung nennt keine internen Adressen. */
    public static function unreachable(): self
    {
        return new self(503, 'encoder_unreachable', 'Der Encoder antwortet gerade nicht. Versuche es gleich noch einmal; bleibt es so, prüfe den Dienst „encoder“.');
    }

    public function toApi(): ApiException
    {
        return new ApiException($this->status, $this->errorCode, $this->getMessage());
    }
}
