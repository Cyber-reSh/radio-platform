<?php

declare(strict_types=1);

namespace App\Edges\Application;

use App\Edges\Domain\EdgeNode;
use App\Settings\Application\SettingsRegistry;
use App\Shared\Application\ApiException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Nimmt den Stand der Edge-Server von eas an. Jeder Bericht ist vollständig und ersetzt den vorigen; ein verlorener
 * Bericht heilt mit dem nächsten.
 */
final readonly class EdgeReports
{
    private const MAX_NODES = 5000;
    private const MAX_GROUPS = 500;
    private const MAX_PROBLEMS = 50;
    private const MAX_ADDRESSES = 8;
    private const MAX_MOUNTS = 5000;
    private const MOUNT_PATTERN = '~^/[\x21-\x7E]{1,254}$~';
    private const COUNTS = ['provisioning', 'ready', 'active', 'draining'];

    public function __construct(
        private EntityManagerInterface $em,
        private NodeGroupSync $sync,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    /** @param array<mixed> $report {sent_at, nodes, groups, problems} */
    public function store(array $report): void
    {
        $sentAt = $report['sent_at'] ?? null;
        if (!\is_int($sentAt) || $sentAt < 0) {
            throw $this->invalid('„sent_at“ muss die Zeit des Berichts in Sekunden seit 1970 sein.');
        }
        $nodes = $this->nodes($report['nodes'] ?? null);
        $groups = $this->groups($report['groups'] ?? null);
        $problems = $this->problems($report['problems'] ?? null);

        $now = $this->clock->now();
        $status = $this->sync->status();
        $previous = $status->reportReceivedAt();
        $fresh = $previous !== null && $now->getTimestamp() - $previous->getTimestamp() <= $this->settings->int('edges.report_stale_seconds');
        // Ein älterer Bericht, der einen neueren überholt hat, ändert nichts. Nach langer Stille zählt jeder Bericht,
        // auch wenn die Uhr von eas inzwischen zurückgestellt wurde.
        if ($fresh && $status->reportSentAt() !== null && $sentAt < $status->reportSentAt()) {
            return;
        }

        /** @var array<string, EdgeNode> $known */
        $known = [];
        foreach ($this->em->getRepository(EdgeNode::class)->findAll() as $node) {
            $known[$node->hostname()] = $node;
        }
        foreach ($nodes as $hostname => $values) {
            $node = $known[$hostname] ?? null;
            if ($node === null) {
                $node = new EdgeNode($hostname, $values['group'], $now);
                $this->em->persist($node);
            }
            $node->report($values['group'], $values['state'], $values['since'], $values['addresses'], $values['tx_bps'], $values['rx_bps'], $values['listeners'], $values['mounts'], $values['message'], $now);
            unset($known[$hostname]);
        }
        // Was eas nicht mehr nennt und keine Zugangsdaten mehr hat, ist abgebaut und vergessen.
        foreach ($known as $node) {
            if (!$node->hasCredentials()) {
                $this->em->remove($node);
            }
        }
        $status->recordReport($sentAt, $groups, $problems, $now);
        $this->em->flush();
    }

    /** @return array<string, array{group: string, state: string, since: ?\DateTimeImmutable, addresses: list<string>, tx_bps: ?int, rx_bps: ?int, listeners: ?int, mounts: ?array<string, int>, message: ?string}> */
    private function nodes(mixed $list): array
    {
        if (!\is_array($list) || !array_is_list($list) || \count($list) > self::MAX_NODES) {
            throw $this->invalid(\sprintf('„nodes“ muss eine Liste mit höchstens %d Servern sein.', self::MAX_NODES));
        }
        $nodes = [];
        foreach ($list as $index => $node) {
            $where = \sprintf('Server %d', $index + 1);
            if (!\is_array($node)) {
                throw $this->invalid("$where in „nodes“ ist kein Objekt.");
            }
            $hostname = $node['hostname'] ?? null;
            if (!\is_string($hostname) || preg_match(EdgeNode::HOSTNAME_PATTERN, $hostname) !== 1) {
                throw $this->invalid("$where: „hostname“ darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten, höchstens 63 Zeichen.");
            }
            $group = $node['group'] ?? null;
            if (!\is_string($group) || preg_match('~^[a-z0-9-]{1,32}$~', $group) !== 1) {
                throw $this->invalid("$where ($hostname): „group“ muss der Name einer Knotengruppe sein.");
            }
            $state = $node['state'] ?? null;
            if (!\is_string($state) || !\in_array($state, EdgeNode::STATES, true)) {
                throw $this->invalid(\sprintf('%s (%s): „state“ kennt nur %s.', $where, $hostname, implode(', ', EdgeNode::STATES)));
            }
            $since = $node['since'] ?? null;
            if ($since !== null && (!\is_int($since) || $since < 0)) {
                throw $this->invalid("$where ($hostname): „since“ muss eine Zeit in Sekunden seit 1970 sein.");
            }
            $addresses = $node['addresses'] ?? [];
            if (!\is_array($addresses) || !array_is_list($addresses) || \count($addresses) > self::MAX_ADDRESSES) {
                throw $this->invalid(\sprintf('%s (%s): „addresses“ muss eine Liste mit höchstens %d IP-Adressen sein.', $where, $hostname, self::MAX_ADDRESSES));
            }
            foreach ($addresses as $address) {
                if (!\is_string($address) || filter_var($address, \FILTER_VALIDATE_IP) === false) {
                    throw $this->invalid("$where ($hostname): „addresses“ enthält etwas, das keine IP-Adresse ist.");
                }
            }
            $numbers = [];
            foreach (['tx_bps', 'rx_bps', 'listeners'] as $key) {
                $value = $node[$key] ?? null;
                if ($value !== null && (!\is_int($value) || $value < 0)) {
                    throw $this->invalid("$where ($hostname): „{$key}“ muss eine Zahl ab 0 sein oder fehlen.");
                }
                $numbers[$key] = $value;
            }
            $mounts = $node['mounts'] ?? null;
            if ($mounts !== null) {
                if (!\is_array($mounts) || \count($mounts) > self::MAX_MOUNTS) {
                    throw $this->invalid(\sprintf('%s (%s): „mounts“ muss ein Objekt aus Mount und Hörerzahl sein, mit höchstens %d Einträgen.', $where, $hostname, self::MAX_MOUNTS));
                }
                foreach ($mounts as $mount => $count) {
                    if (!\is_string($mount) || preg_match(self::MOUNT_PATTERN, $mount) !== 1 || !\is_int($count) || $count < 0) {
                        throw $this->invalid("$where ($hostname): „mounts“ erwartet je Eintrag einen Pfad wie /sender/mp3 und eine Hörerzahl ab 0.");
                    }
                    $mounts[$mount] = min($count, 2_000_000_000);
                }
            }
            $nodes[$hostname] = [
                'group' => $group,
                'state' => $state,
                'since' => $since === null ? null : new \DateTimeImmutable('@'.$since),
                'addresses' => $addresses,
                'tx_bps' => $numbers['tx_bps'],
                'rx_bps' => $numbers['rx_bps'],
                'listeners' => $numbers['listeners'] === null ? null : min($numbers['listeners'], 2_000_000_000),
                'mounts' => $mounts,
                'message' => $this->text($node['message'] ?? null, "$where ($hostname): „message“"),
            ];
        }

        return $nodes;
    }

    /** @return list<array<string, mixed>> */
    private function groups(mixed $list): array
    {
        if (!\is_array($list) || !array_is_list($list) || \count($list) > self::MAX_GROUPS) {
            throw $this->invalid(\sprintf('„groups“ muss eine Liste mit höchstens %d Gruppen sein.', self::MAX_GROUPS));
        }
        $groups = [];
        foreach ($list as $group) {
            $name = \is_array($group) ? ($group['name'] ?? null) : null;
            if (!\is_string($name) || preg_match('~^[a-z0-9-]{1,32}$~', $name) !== 1) {
                throw $this->invalid('Jede Gruppe in „groups“ braucht ihren Namen.');
            }
            $entry = ['name' => $name];
            foreach (self::COUNTS as $key) {
                $value = $group[$key] ?? null;
                if (!\is_int($value) || $value < 0) {
                    throw $this->invalid("Gruppe „{$name}“ in „groups“: „{$key}“ muss eine Zahl ab 0 sein.");
                }
                $entry[$key] = $value;
            }
            $usage = $group['usage_percent'] ?? null;
            if ($usage !== null && (!\is_int($usage) || $usage < 0)) {
                throw $this->invalid("Gruppe „{$name}“ in „groups“: „usage_percent“ muss eine Zahl ab 0 sein oder fehlen.");
            }
            $entry['usage_percent'] = $usage;
            $entry['message'] = $this->text($group['message'] ?? null, "Gruppe „{$name}“ in „groups“: „message“");
            $groups[] = $entry;
        }

        return $groups;
    }

    /** @return list<string> */
    private function problems(mixed $list): array
    {
        if (!\is_array($list) || !array_is_list($list)) {
            throw $this->invalid('„problems“ muss eine Liste von Meldungen sein.');
        }
        $problems = [];
        foreach (\array_slice($list, 0, self::MAX_PROBLEMS) as $problem) {
            $problems[] = $this->text($problem, 'Jeder Eintrag in „problems“') ?? throw $this->invalid('Jeder Eintrag in „problems“ muss ein Text sein.');
        }

        return $problems;
    }

    private function text(mixed $value, string $what): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw $this->invalid("$what muss ein Text sein oder fehlen.");
        }
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, EdgeNode::MESSAGE_MAX_LENGTH);
    }

    private function invalid(string $detail): ApiException
    {
        return ApiException::invalid('Der Bericht von eas passt nicht: '.$detail.' Prüfe, ob eas und control dieselbe Version haben.');
    }
}
