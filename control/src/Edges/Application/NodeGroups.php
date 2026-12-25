<?php

declare(strict_types=1);

namespace App\Edges\Application;

use App\Edges\Domain\NodeGroup;
use App\Shared\Application\ApiException;
use App\Shared\Presentation\JsonInput;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Knotengruppen lesen und Eingaben prüfen. Die Grenzen entsprechen dem, was eas aus dem Dokument annimmt.
 */
final readonly class NodeGroups
{
    public const NAME_PATTERN = '~^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$~';
    private const SLUG_PATTERN = '~^[a-z0-9-]{1,32}$~';

    /** Feld => [Bezeichnung, kleinster Wert, größter Wert] */
    private const NUMBERS = [
        'capacity_tx_mbit' => ['Bandbreite zum Senden', 1, 100000],
        'capacity_rx_mbit' => ['Bandbreite zum Empfangen', 1, 100000],
        'scale_up_percent' => ['Ausbau ab', 2, 100],
        'scale_down_percent' => ['Abbau unter', 1, 99],
        'min_active' => ['Mindestens aktiv', 1, 100],
        'max_nodes' => ['Höchstens Server', 1, 100],
        'min_spare' => ['Reserve mindestens', 0, 100],
        'max_spare' => ['Reserve höchstens', 0, 100],
    ];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<NodeGroup> */
    public function all(): array
    {
        return $this->em->getRepository(NodeGroup::class)->findBy([], ['name' => 'ASC']);
    }

    public function find(string $name): ?NodeGroup
    {
        return $this->em->getRepository(NodeGroup::class)->findOneBy(['name' => $name]);
    }

    public function get(string $name): NodeGroup
    {
        return $this->find($name) ?? throw ApiException::notFound(\sprintf('Die Knotengruppe „%s“ gibt es nicht. Lade die Seite neu, vielleicht hat sie jemand gelöscht.', $name));
    }

    public function name(JsonInput $input): string
    {
        $name = $input->requiredString('name', 'Name', 64);
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            $message = 'Der Name darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten, höchstens 32 Zeichen, und beginnt und endet mit einem Buchstaben oder einer Ziffer, etwa „nord“.';
            throw ApiException::invalid($message, ['name' => $message]);
        }

        return $name;
    }

    /**
     * Liest die Werte einer Gruppe. Beim Ändern gelten für fehlende Felder die gespeicherten Werte.
     *
     * @return array<string, int|string>
     */
    public function values(JsonInput $input, ?NodeGroup $current): array
    {
        $stored = $current?->toArray() ?? [];
        $numbers = $this->numbers($input, $current);
        $values = $numbers;
        foreach (['server_type' => ['Servertyp', 'cpx21'], 'location' => ['Standort', 'fsn1']] as $key => [$label, $example]) {
            $value = $input->string($key, $label, $current === null, 64, 1) ?? (string) $stored[$key];
            if (preg_match(self::SLUG_PATTERN, $value) !== 1) {
                $message = \sprintf('„%s“ besteht aus Kleinbuchstaben, Ziffern und Bindestrichen, höchstens 32 Zeichen, etwa %s. So nennt der Anbieter ihn in seiner Liste.', $label, $example);
                throw ApiException::invalid($message, [$key => $message]);
            }
            $values[$key] = $value;
        }
        if ($numbers['scale_down_percent'] >= $numbers['scale_up_percent']) {
            $this->reject('scale_down_percent', \sprintf('Der Abbau (%d %%) muss unter dem Ausbau (%d %%) liegen, sonst baut die Gruppe Server ab und gleich wieder auf. Wähle für den Abbau einen kleineren Wert.', $numbers['scale_down_percent'], $numbers['scale_up_percent']));
        }
        if ($numbers['min_active'] > $numbers['max_nodes']) {
            $this->reject('min_active', \sprintf('„Mindestens aktiv“ (%d) darf höchstens so groß sein wie „Höchstens Server“ (%d). Senke den einen Wert oder erhöhe den anderen.', $numbers['min_active'], $numbers['max_nodes']));
        }
        if ($numbers['min_spare'] > $numbers['max_spare']) {
            $this->reject('min_spare', \sprintf('„Reserve mindestens“ (%d) darf höchstens so groß sein wie „Reserve höchstens“ (%d). Senke den einen Wert oder erhöhe den anderen.', $numbers['min_spare'], $numbers['max_spare']));
        }
        if ($numbers['min_active'] + $numbers['min_spare'] > $numbers['max_nodes']) {
            $this->reject('max_nodes', \sprintf('„Mindestens aktiv“ und „Reserve mindestens“ brauchen zusammen %d Server, erlaubt sind höchstens %d. Erhöhe „Höchstens Server“ oder senke einen der beiden Werte.', $numbers['min_active'] + $numbers['min_spare'], $numbers['max_nodes']));
        }

        return $values;
    }

    /**
     * Die Zahlen einer Gruppe in den Grenzen aus NUMBERS. Beim Ändern gilt für ein fehlendes Feld der gespeicherte Wert.
     *
     * @return array<string, int>
     */
    private function numbers(JsonInput $input, ?NodeGroup $current): array
    {
        $stored = $current?->toArray() ?? [];
        $numbers = [];
        foreach (self::NUMBERS as $key => [$label, $min, $max]) {
            $numbers[$key] = $input->int($key, $label, $current === null, $min, $max) ?? (int) $stored[$key];
        }

        return $numbers;
    }

    private function reject(string $field, string $message): never
    {
        throw ApiException::invalid($message, [$field => $message]);
    }
}
