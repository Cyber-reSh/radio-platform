<?php

declare(strict_types=1);

namespace App\Stats\Infrastructure;

use Doctrine\DBAL\Connection;

/**
 * Monatspartitionen von stats_sessions (Name stats_sessions_JJJJMM, Grenzen in UTC).
 */
final readonly class SessionPartitions
{
    public function __construct(private Connection $db)
    {
    }

    /**
     * Legt die Partitionen vom Monat von $from bis $monthsAhead Monate danach an. Vorhandene bleiben unverändert.
     *
     * @return list<string> neu angelegte Partitionen
     */
    public function ensure(\DateTimeImmutable $from, int $monthsAhead): array
    {
        $month = $from->setTimezone(new \DateTimeZone('UTC'))->modify('first day of this month')->setTime(0, 0);
        $existing = array_flip($this->names());
        $created = [];
        for ($i = 0; $i <= $monthsAhead; ++$i) {
            $start = $month->modify(\sprintf('+%d months', $i));
            $name = self::name($start);
            if (isset($existing[$name])) {
                continue;
            }
            $end = $start->modify('+1 month');
            $this->db->executeStatement(\sprintf(
                'CREATE TABLE IF NOT EXISTS %s PARTITION OF stats_sessions FOR VALUES FROM (%s) TO (%s)',
                $this->db->quoteSingleIdentifier($name),
                $this->db->quote($start->format('Y-m-d H:i:sP')),
                $this->db->quote($end->format('Y-m-d H:i:sP')),
            ));
            $created[] = $name;
        }

        return $created;
    }

    /**
     * Entfernt die Partitionen ganzer Monate vor dem Monat von $month samt ihren Sitzungen.
     *
     * @return list<string> entfernte Partitionen
     */
    public function dropBefore(\DateTimeImmutable $month): array
    {
        $first = self::name($month);
        $dropped = [];
        foreach ($this->names() as $name) {
            if (preg_match('~^stats_sessions_[0-9]{6}$~', $name) === 1 && $name < $first) {
                $this->db->executeStatement('DROP TABLE '.$this->db->quoteSingleIdentifier($name));
                $dropped[] = $name;
            }
        }

        return $dropped;
    }

    /** @return list<string> */
    public function names(): array
    {
        /** @var list<string> */
        return $this->db->fetchFirstColumn(
            "SELECT c.relname FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid JOIN pg_class p ON p.oid = i.inhparent
             WHERE p.relname = 'stats_sessions' ORDER BY c.relname",
        );
    }

    public static function name(\DateTimeImmutable $month): string
    {
        return 'stats_sessions_'.$month->setTimezone(new \DateTimeZone('UTC'))->format('Ym');
    }
}
