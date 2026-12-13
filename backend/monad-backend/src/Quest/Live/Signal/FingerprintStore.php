<?php

declare(strict_types=1);

namespace App\Quest\Live\Signal;

use App\Quest\Live\LiveStore;
use Doctrine\DBAL\Connection;

/**
 * Stops at surveyed cards: the median RSSI per node over one hold, kept per floor and card.
 *
 * Two sources: `seed` rows imported from a study (`app:live:fingerprints:import`, which replaces the
 * floor's seed rows) and `live` rows written when a radio-hunt hold completes. A read returns the
 * newest KEEP_PER_TARGET stops of each card, so old stops age out as games add new ones; nothing
 * is deleted.
 *
 * Only node medians and the run id are kept: no device identity, no time series.
 */
final class FingerprintStore
{
    /**
     * An assumption, not a measurement: the Open Day gave at most 5 stops per card, and 20 keeps
     * several game days without letting one day's furniture dominate.
     */
    public const KEEP_PER_TARGET = 20;

    public function __construct(private readonly Connection $db)
    {
    }

    /** @param array<string, float> $medians node => dBm */
    public function add(string $floor, string $target, array $medians, string $source, ?string $runId, float $at): void
    {
        $this->db->insert('radio_fingerprints', [
            'floor' => $floor,
            'target' => strtolower($target),
            'medians' => json_encode($medians, JSON_THROW_ON_ERROR),
            'nodes' => count($medians),
            'source' => $source,
            'run_id' => $runId,
            'recorded_at' => LiveStore::stamp($at),
        ]);
    }

    /**
     * Replace every seed row of one floor. Live rows stay.
     *
     * @param list<array{target: string, medians: array<string, float>, at: float}> $stops
     * @return int rows written
     */
    public function replaceSeeds(string $floor, array $stops): int
    {
        return $this->db->transactional(function () use ($floor, $stops): int {
            $this->db->executeStatement("DELETE FROM radio_fingerprints WHERE floor = ? AND source = 'seed'", [$floor]);
            foreach ($stops as $stop) {
                $this->add($floor, $stop['target'], $stop['medians'], 'seed', null, $stop['at']);
            }

            return count($stops);
        });
    }

    /**
     * The newest stops of every card on one floor.
     *
     * @return list<array{target: string, medians: array<string, float>}>
     */
    public function forFloor(string $floor): array
    {
        $rows = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT target, medians FROM (
                  SELECT target, medians, row_number() OVER (PARTITION BY target ORDER BY recorded_at DESC, id DESC) AS k
                  FROM radio_fingerprints WHERE floor = :f
                ) newest
                WHERE k <= :keep
                ORDER BY target, k
                SQL,
            ['f' => $floor, 'keep' => self::KEEP_PER_TARGET],
        );
        $out = [];
        foreach ($rows as $r) {
            $medians = [];
            foreach ((array) json_decode((string) $r['medians'], true, 4, JSON_THROW_ON_ERROR) as $node => $dbm) {
                $medians[strtolower((string) $node)] = (float) $dbm;
            }
            $out[] = ['target' => (string) $r['target'], 'medians' => $medians];
        }

        return $out;
    }
}
