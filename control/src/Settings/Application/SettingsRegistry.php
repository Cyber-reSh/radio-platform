<?php

declare(strict_types=1);

namespace App\Settings\Application;

use App\Accounts\Domain\User;
use App\Settings\Domain\Setting;
use App\Shared\Application\AuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Liest und schreibt Laufzeit-Einstellungen. Ohne gespeicherten Wert gilt die Vorgabe aus Definitions.
 */
final class SettingsRegistry implements ResetInterface
{
    /** @var array<string, mixed>|null */
    private ?array $stored = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditRecorder $audit,
    ) {
    }

    public function definition(string $key): SettingDefinition
    {
        $definitions = Definitions::all();
        if (!isset($definitions[$key])) {
            throw new SettingValidationError(sprintf('Die Einstellung „%s“ gibt es nicht. Prüfe den Namen in der Liste der Einstellungen.', $key), $key);
        }

        return $definitions[$key];
    }

    /** @return int|string|bool|list<string> */
    public function get(string $key): int|string|bool|array
    {
        $definition = $this->definition($key);
        $stored = $this->loadStored();

        return array_key_exists($key, $stored) ? $stored[$key] : $definition->default;
    }

    public function int(string $key): int
    {
        $value = $this->get($key);

        return \is_int($value) ? $value : (int) $value;
    }

    public function string(string $key): string
    {
        $value = $this->get($key);

        return \is_string($value) ? $value : (string) json_encode($value);
    }

    /** @return list<string> */
    public function list(string $key): array
    {
        $value = $this->get($key);

        return \is_array($value) ? array_map('strval', $value) : [];
    }

    /**
     * Prüft und speichert einen Wert. Der Aufrufer muss nichts mehr flushen.
     */
    public function set(string $key, mixed $value, ?User $actor): void
    {
        $definition = $this->definition($key);
        $normalized = $this->validate($definition, $value);
        $old = $this->get($key);

        $setting = $this->em->find(Setting::class, $key);
        if ($setting === null) {
            $setting = new Setting($key, $normalized, $actor?->id());
            $this->em->persist($setting);
        } else {
            $setting->change($normalized, $actor?->id());
        }
        $this->audit->record($actor, 'setting.changed', 'setting', $key, ['old' => $old, 'new' => $normalized]);
        $this->em->flush();
        $this->stored = null;
    }

    /**
     * Vergisst die gelesenen Werte, damit lange laufende Worker Änderungen sehen.
     */
    public function reset(): void
    {
        $this->stored = null;
    }

    /**
     * Setzt eine Einstellung auf die Vorgabe zurück.
     */
    public function restoreDefault(string $key, ?User $actor): void
    {
        $definition = $this->definition($key);
        $setting = $this->em->find(Setting::class, $key);
        if ($setting !== null) {
            $old = $setting->value();
            $this->em->remove($setting);
            $this->audit->record($actor, 'setting.reset', 'setting', $key, ['old' => $old, 'new' => $definition->default]);
            $this->em->flush();
        }
        $this->stored = null;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $result = [];
        foreach (Definitions::all() as $key => $definition) {
            $result[] = $definition->toArray() + ['value' => $this->get($key), 'is_default' => !array_key_exists($key, $this->loadStored())];
        }

        return $result;
    }

    /** @return int|string|bool|list<string> */
    private function validate(SettingDefinition $d, mixed $value): int|string|bool|array
    {
        $label = $d->label;

        switch ($d->type) {
            case SettingDefinition::TYPE_INT:
                if (\is_string($value) && preg_match('/^-?\d+$/', trim($value))) {
                    $value = (int) trim($value);
                }
                if (!\is_int($value)) {
                    throw new SettingValidationError(sprintf('Der Wert für „%s“ muss eine ganze Zahl sein.', $label), $d->key);
                }
                if (($d->min !== null && $value < $d->min) || ($d->max !== null && $value > $d->max)) {
                    throw new SettingValidationError(sprintf('Der Wert für „%s“ muss zwischen %d und %d%s liegen.', $label, $d->min, $d->max, $d->unit !== '' ? ' '.$d->unit : ''), $d->key);
                }
                if ($d->allowed !== null && !\in_array($value, $d->allowed, true)) {
                    throw new SettingValidationError(sprintf('Für „%s“ sind nur diese Werte erlaubt: %s%s.', $label, implode(', ', $d->allowed), $d->unit !== '' ? ' '.$d->unit : ''), $d->key);
                }

                return $value;

            case SettingDefinition::TYPE_BOOL:
                if (!\is_bool($value)) {
                    throw new SettingValidationError(sprintf('Der Wert für „%s“ muss „an“ oder „aus“ sein.', $label), $d->key);
                }

                return $value;

            case SettingDefinition::TYPE_STRING:
                if (!\is_string($value) || trim($value) === '') {
                    throw new SettingValidationError(sprintf('„%s“ darf nicht leer sein.', $label), $d->key);
                }
                $value = trim($value);
                if ($d->max !== null && mb_strlen($value) > $d->max) {
                    throw new SettingValidationError(sprintf('„%s“ darf höchstens %d Zeichen lang sein.', $label, $d->max), $d->key);
                }
                if ($d->allowed !== null && !\in_array($value, $d->allowed, true)) {
                    throw new SettingValidationError(sprintf('Für „%s“ sind nur diese Werte erlaubt: %s.', $label, implode(', ', $d->allowed)), $d->key);
                }
                if ($d->itemPattern !== null && !preg_match($d->itemPattern, $value)) {
                    throw new SettingValidationError(sprintf('„%s“ hat nicht die erwartete Form. %s', $label, $d->itemHint), $d->key);
                }

                return $value;

            case SettingDefinition::TYPE_LIST:
                if (\is_string($value)) {
                    $value = preg_split('/\R/', $value) ?: [];
                }
                if (!\is_array($value)) {
                    throw new SettingValidationError(sprintf('„%s“ muss eine Liste sein, ein Eintrag je Zeile.', $label), $d->key);
                }
                $items = [];
                foreach ($value as $item) {
                    if (!\is_string($item)) {
                        throw new SettingValidationError(sprintf('Jeder Eintrag in „%s“ muss ein Text sein.', $label), $d->key);
                    }
                    $item = trim($item);
                    if ($item === '') {
                        continue;
                    }
                    if ($d->itemPattern !== null && !preg_match($d->itemPattern, $item)) {
                        throw new SettingValidationError(sprintf('Der Eintrag „%s“ in „%s“ passt nicht. %s', $item, $label, $d->itemHint), $d->key);
                    }
                    $items[] = $item;
                }
                $items = array_values(array_unique($items));
                $count = \count($items);
                if (($d->min !== null && $count < $d->min) || ($d->max !== null && $count > $d->max)) {
                    throw new SettingValidationError(sprintf('„%s“ braucht zwischen %d und %d Einträge.', $label, $d->min, $d->max), $d->key);
                }

                return $items;
        }

        throw new \LogicException('Unbekannter Typ '.$d->type);
    }

    /** @return array<string, mixed> */
    private function loadStored(): array
    {
        if ($this->stored === null) {
            $this->stored = [];
            /** @var list<Setting> $settings */
            $settings = $this->em->getRepository(Setting::class)->findAll();
            foreach ($settings as $setting) {
                $this->stored[$setting->key()] = $setting->value();
            }
        }

        return $this->stored;
    }
}
