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

    public static function unreachable(string $reason): self
    {
        return new self(503, 'encoder_unreachable', sprintf('Der Encoder antwortet gerade nicht (%s). Versuche es gleich noch einmal; bleibt es so, prüfe den Dienst „encoder“.', $reason));
    }

    public function toApi(): ApiException
    {
        return new ApiException($this->status, $this->errorCode, $this->getMessage());
    }
}
