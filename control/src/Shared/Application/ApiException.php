<?php

declare(strict_types=1);

namespace App\Shared\Application;

/**
 * Fehler mit Statuscode, englischer Kennung und deutscher Meldung für die API.
 */
final class ApiException extends \RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $message): self
    {
        return new self(404, 'not_found', $message);
    }

    public static function forbidden(string $message = 'Dafür fehlen dir die Rechte. Frag einen Administrator deines Senders.'): self
    {
        return new self(403, 'forbidden', $message);
    }

    /** @param array<string, mixed> $details */
    public static function conflict(string $code, string $message, array $details = []): self
    {
        return new self(409, $code, $message, $details);
    }

    /** @param array<string, string> $fields Meldung je Feld */
    public static function invalid(string $message, array $fields = []): self
    {
        return new self(422, 'invalid_input', $message, $fields === [] ? [] : ['fields' => $fields]);
    }
}
