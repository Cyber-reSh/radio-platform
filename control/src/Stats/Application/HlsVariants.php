<?php

declare(strict_types=1);

namespace App\Stats\Application;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Qualitäten von HLS in der Statistik. Aufteilungen nach Stream arbeiten mit der Kennung eines Streams; eine Qualität
 * wie „aac-96“ bekommt deshalb eine feste Kennung aus ihrem Namen. stats_hls_variants hält den Namen dazu, auch für
 * Qualitäten, die nicht mehr in „hls.audio_ladder“ stehen.
 */
final readonly class HlsVariants
{
    /** Namensraum der Kennungen (UUID Version 5); eine Änderung trennt neue Daten von den bisherigen. */
    private const NAMESPACE = '0b0f6c3e-5b1c-5d0e-9a53-7c1f2e4d8a60';
    private const LABEL_PREFIX = 'HLS ';

    public function __construct(private Connection $db)
    {
    }

    /** Kennung der Qualität, in jeder Installation dieselbe. */
    public static function id(string $variant): string
    {
        return Uuid::v5(Uuid::fromString(self::NAMESPACE), 'hls:'.$variant)->toRfc4122();
    }

    /**
     * Merkt sich die Namen. Sortiert in einer Anweisung, damit zwei Worker nicht übers Kreuz aufeinander warten.
     *
     * @param list<string> $variants
     */
    public function remember(array $variants): void
    {
        $variants = array_values(array_unique($variants));
        if ($variants === []) {
            return;
        }
        sort($variants, \SORT_STRING);
        $this->db->executeStatement(
            'INSERT INTO stats_hls_variants (id, variant)
             SELECT i, v FROM unnest(?::uuid[], ?::text[]) AS t(i, v) ORDER BY v
             ON CONFLICT DO NOTHING',
            ['{'.implode(',', array_map(self::id(...), $variants)).'}', '{'.implode(',', array_map(static fn (string $v): string => '"'.$v.'"', $variants)).'}'],
        );
    }

    /** @return array<string, string> Kennung → Name in Aufteilungen, etwa „HLS aac-96“ */
    public function labels(): array
    {
        $labels = [];
        foreach ($this->db->fetchAllKeyValue('SELECT id, variant FROM stats_hls_variants') as $id => $variant) {
            $labels[(string) $id] = self::LABEL_PREFIX.$variant;
        }

        return $labels;
    }
}
