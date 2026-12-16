<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Psr\Log\AbstractLogger;

/** Sammelt Log-Einträge, damit Tests prüfen können, was Betreiber im Log lesen. */
final class TestLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $text = (string) $message;
        foreach ($context as $key => $value) {
            if (\is_scalar($value) || $value instanceof \Stringable) {
                $text = str_replace('{'.$key.'}', (string) $value, $text);
            }
        }
        $this->records[] = ['level' => (string) $level, 'message' => $text];
    }

    public function hasWarningThatContains(string $needle): bool
    {
        foreach ($this->records as $record) {
            if ($record['level'] === 'warning' && str_contains($record['message'], $needle)) {
                return true;
            }
        }

        return false;
    }
}
