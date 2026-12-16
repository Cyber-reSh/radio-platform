<?php

declare(strict_types=1);

namespace App\Sound\Application;

/**
 * Ein Regler der Klangbearbeitung: Stufe, Texte, Grenzen und Vorgabe. Schalter einer Stufe haben den Typ bool.
 */
final readonly class SoundParameter
{
    public const TYPE_FLOAT = 'float';
    public const TYPE_BOOL = 'bool';

    /**
     * @param float|null $neutral Wert, bei dem die Stufe nichts verändert; gilt, solange die Stufe ausgeschaltet ist
     */
    public function __construct(
        public string $key,
        public string $stage,
        public string $label,
        public string $type,
        public float|bool $default,
        public string $description,
        public float $min = 0.0,
        public float $max = 1.0,
        public float $step = 1.0,
        public string $unit = '',
        public bool $advanced = false,
        public ?float $neutral = null,
    ) {
    }

    public function isBool(): bool
    {
        return $this->type === self::TYPE_BOOL;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'stage' => $this->stage,
            'label' => $this->label,
            'type' => $this->type,
            'default' => $this->default,
            'description' => $this->description,
            'min' => $this->isBool() ? null : $this->min,
            'max' => $this->isBool() ? null : $this->max,
            'step' => $this->isBool() ? null : $this->step,
            'unit' => $this->unit,
            'advanced' => $this->advanced,
        ];
    }
}
