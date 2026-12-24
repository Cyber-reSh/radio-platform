<?php

declare(strict_types=1);

namespace App\Stats\Application;

/**
 * Knoten, die das Zugriffsprotokoll liefern dürfen. Sie stehen in INGEST_TOKENS als „knoten=token“, durch Komma getrennt;
 * jedes Token hat mindestens MIN_LENGTH Zeichen.
 */
final class IngestTokens
{
    public const MIN_LENGTH = 32;

    /** @var array<string, string> Knoten => Token */
    private array $tokens = [];

    private ?string $error = null;

    public function __construct(string $tokens)
    {
        foreach (array_filter(array_map('trim', explode(',', $tokens))) as $entry) {
            if (preg_match('~^([a-z0-9][a-z0-9-]{0,62})=(\S+)$~', $entry, $m) !== 1) {
                $this->error = 'INGEST_TOKENS enthält einen Eintrag ohne die Form „knoten=token“. Erlaubt sind Kleinbuchstaben, Ziffern und Bindestriche im Namen.';
                break;
            }
            if (\strlen($m[2]) < self::MIN_LENGTH) {
                $this->error = \sprintf('Das Token für den Knoten „%s“ in INGEST_TOKENS ist kürzer als %d Zeichen. Erzeuge es mit „openssl rand -hex 32“.', $m[1], self::MIN_LENGTH);
                break;
            }
            $this->tokens[$m[1]] = $m[2];
        }
    }

    /** Grund, warum INGEST_TOKENS nicht taugt, sonst null. */
    public function error(): ?string
    {
        return $this->error;
    }

    /** @return list<string> */
    public function nodes(): array
    {
        return array_map('strval', array_keys($this->tokens));
    }

    public function nodeFor(string $given): ?string
    {
        foreach ($this->tokens as $node => $token) {
            if (hash_equals($token, $given)) {
                return (string) $node;
            }
        }

        return null;
    }
}
