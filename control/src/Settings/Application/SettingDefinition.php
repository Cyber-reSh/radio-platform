<?php

declare(strict_types=1);

namespace App\Settings\Application;

/**
 * Beschreibt eine Laufzeit-Einstellung: Typ, Vorgabe, Grenzen und die Texte für Oberfläche und Fehlermeldungen.
 */
final readonly class SettingDefinition
{
    public const TYPE_INT = 'int';
    public const TYPE_STRING = 'string';
    public const TYPE_BOOL = 'bool';
    public const TYPE_LIST = 'list';

    /**
     * @param int|string|bool|list<string> $default
     * @param list<string>|list<int>|null $allowed erlaubte Werte bei Texten und ganzen Zahlen
     * @param string|null       $itemPattern Muster für einen Text oder jeden Eintrag einer Liste
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $type,
        public int|string|bool|array $default,
        public string $description,
        public ?int $min = null,
        public ?int $max = null,
        public string $unit = '',
        public ?array $allowed = null,
        public ?string $itemPattern = null,
        public string $itemHint = '',
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'default' => $this->default,
            'description' => $this->description,
            'min' => $this->min,
            'max' => $this->max,
            'unit' => $this->unit,
            'allowed' => $this->allowed,
            'item_hint' => $this->itemHint,
        ];
    }
}
