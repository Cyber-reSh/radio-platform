<?php

declare(strict_types=1);

namespace App\Shared\Presentation;

use App\Shared\Application\ApiException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Liest den JSON-Inhalt einer Anfrage und prüft Felder mit deutschen Meldungen.
 */
final readonly class JsonInput
{
    /** @param array<string, mixed> $data */
    private function __construct(private array $data)
    {
    }

    public static function of(Request $request): self
    {
        $content = trim($request->getContent());
        if ($content === '') {
            return new self([]);
        }
        try {
            $data = json_decode($content, true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiException(400, 'invalid_json', 'Die Anfrage enthält kein gültiges JSON. Prüfe den Inhalt und schick sie noch einmal.');
        }
        if (!\is_array($data) || array_is_list($data) && $data !== []) {
            throw new ApiException(400, 'invalid_json', 'Die Anfrage muss ein JSON-Objekt sein, zum Beispiel {"name": "…"}.');
        }

        return new self($data);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->data);
    }

    public function raw(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    /** Einzeilige Felder lehnen Steuerzeichen ab (Zeilenumbrüche würden etwa Wiedergabelisten und Mailbetreffe verfälschen); `$multiline` erlaubt Zeilenumbrüche und Tabulator. */
    public function string(string $key, string $label, bool $required = true, int $max = 255, int $min = 0, bool $multiline = false): ?string
    {
        $value = $this->data[$key] ?? null;
        if ($value === null || (\is_string($value) && trim($value) === '')) {
            if ($required) {
                throw ApiException::invalid(sprintf('Bitte gib „%s“ an.', $label), [$key => sprintf('Bitte gib „%s“ an.', $label)]);
            }

            return null;
        }
        if (!\is_string($value) && !\is_int($value)) {
            throw ApiException::invalid(sprintf('„%s“ muss ein Text sein.', $label), [$key => sprintf('„%s“ muss ein Text sein.', $label)]);
        }
        $value = trim((string) $value);
        $forbidden = $multiline ? '/[^\P{Cc}\n\r\t]/u' : '/\p{Cc}/u';
        if (preg_match($forbidden, $value) === 1) {
            $message = $multiline
                ? sprintf('„%s“ enthält Steuerzeichen. Entferne sie oder tippe den Text neu, Zeilenumbrüche sind erlaubt.', $label)
                : sprintf('„%s“ muss in einer Zeile stehen und darf keine Steuerzeichen enthalten. Entferne Zeilenumbrüche und Sonderzeichen.', $label);
            throw ApiException::invalid($message, [$key => $message]);
        }
        if (mb_strlen($value) > $max) {
            $message = sprintf('„%s“ darf höchstens %d Zeichen haben.', $label, $max);
            throw ApiException::invalid($message, [$key => $message]);
        }
        if (mb_strlen($value) < $min) {
            $message = sprintf('„%s“ braucht mindestens %d Zeichen.', $label, $min);
            throw ApiException::invalid($message, [$key => $message]);
        }

        return $value;
    }

    public function requiredString(string $key, string $label, int $max = 255, int $min = 0, bool $multiline = false): string
    {
        return (string) $this->string($key, $label, true, $max, $min, $multiline);
    }

    public function email(string $key, string $label = 'E-Mail'): string
    {
        $value = mb_strtolower($this->requiredString($key, $label, 180));
        if (filter_var($value, \FILTER_VALIDATE_EMAIL) === false) {
            $message = sprintf('„%s“ ist keine gültige E-Mail-Adresse. Prüfe die Schreibweise.', $value);
            throw ApiException::invalid($message, [$key => $message]);
        }

        return $value;
    }

    public function int(string $key, string $label, bool $required = true, ?int $min = null, ?int $max = null): ?int
    {
        $value = $this->data[$key] ?? null;
        if ($value === null || $value === '') {
            if ($required) {
                throw ApiException::invalid(sprintf('Bitte gib „%s“ an.', $label), [$key => sprintf('Bitte gib „%s“ an.', $label)]);
            }

            return null;
        }
        if (\is_string($value) && preg_match('/^-?\d+$/', $value)) {
            $value = (int) $value;
        }
        if (!\is_int($value)) {
            $message = sprintf('„%s“ muss eine ganze Zahl sein.', $label);
            throw ApiException::invalid($message, [$key => $message]);
        }
        if (($min !== null && $value < $min) || ($max !== null && $value > $max)) {
            $message = sprintf('„%s“ muss zwischen %d und %d liegen.', $label, $min ?? \PHP_INT_MIN, $max ?? \PHP_INT_MAX);
            throw ApiException::invalid($message, [$key => $message]);
        }

        return $value;
    }

    public function bool(string $key, string $label, bool $default = false): bool
    {
        $value = $this->data[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (!\is_bool($value)) {
            $message = sprintf('„%s“ muss an oder aus sein (true oder false).', $label);
            throw ApiException::invalid($message, [$key => $message]);
        }

        return $value;
    }

    /**
     * @param list<string> $allowed
     */
    public function choice(string $key, string $label, array $allowed, bool $required = true): ?string
    {
        $value = $this->string($key, $label, $required, 100);
        if ($value !== null && !\in_array($value, $allowed, true)) {
            $message = sprintf('Für „%s“ sind nur diese Werte erlaubt: %s.', $label, implode(', ', $allowed));
            throw ApiException::invalid($message, [$key => $message]);
        }

        return $value;
    }

    /** @return list<string> */
    public function stringList(string $key, string $label): array
    {
        $value = $this->data[$key] ?? [];
        if (!\is_array($value)) {
            $message = sprintf('„%s“ muss eine Liste sein.', $label);
            throw ApiException::invalid($message, [$key => $message]);
        }
        $result = [];
        foreach ($value as $item) {
            if (!\is_string($item)) {
                $message = sprintf('Jeder Eintrag in „%s“ muss ein Text sein.', $label);
                throw ApiException::invalid($message, [$key => $message]);
            }
            if (trim($item) !== '') {
                $result[] = trim($item);
            }
        }

        return $result;
    }
}
