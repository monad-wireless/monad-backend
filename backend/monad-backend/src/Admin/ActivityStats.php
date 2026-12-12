<?php

namespace App\Admin;

use Doctrine\DBAL\Connection;

/**
 * Counts over a TimeRange for the console's charts (2026-12-11). Plain SQL, grouped in the
 * database, one query per view: the registers hold thousands of rows, and a chart that loads
 * every row to count it in PHP would be the slowest thing on the page.
 *
 * Buckets are UTC hour or day starts (`date_trunc`), labelled in ISO 8601; the console prints
 * them in the admin zone. A day bucket is a UTC day, which in Europe/Bratislava runs 01:00–01:00
 * (02:00 in summer); the "How to read" note on each chart says so.
 *
 * Every number counts RUNS or RECORDINGS or PHONES, never people: no table here counts people
 * except ground truth, which is not mixed in.
 */
final class ActivityStats
{
    private const RUN_STATES = ['completed', 'in_progress', 'failed', 'abandoned'];

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Runs started per bucket, split by how they stand now, and recordings uploaded per bucket.
     *
     * @return array{bucket: string, series: list<array<string, int|string>>, totals: array<string, int>}
     */
    public function timeline(TimeRange $range, \DateTimeImmutable $now): array
    {
        [$from, $to] = $range->sql();
        $first = $range->from === null ? $this->db->fetchOne('SELECT MIN(created_at) FROM quest_enrollments') : null;
        $bucket = $range->bucket($now, is_string($first) ? new \DateTimeImmutable($first, new \DateTimeZone('UTC')) : null);

        [$where, $params] = self::where('e.created_at', $from, $to);
        $runs = $this->db->fetchAllAssociative(
            "SELECT to_char(date_trunc('$bucket', e.created_at), 'YYYY-MM-DD\"T\"HH24:00:00\"Z\"') AS b, e.status, COUNT(*) AS n,
                    COUNT(DISTINCT e.user_id) AS people
               FROM quest_enrollments e $where GROUP BY 1, 2 ORDER BY 1",
            $params,
        );
        [$where, $params] = self::where('s.first_artefact_at', $from, $to);
        $recs = $this->db->fetchAllAssociative(
            "SELECT to_char(date_trunc('$bucket', s.first_artefact_at), 'YYYY-MM-DD\"T\"HH24:00:00\"Z\"') AS b, COUNT(*) AS n,
                    COALESCE(SUM((SELECT COALESCE(SUM((a.value->>'bytes')::bigint), 0) FROM jsonb_each(s.artefacts) a)), 0) AS bytes
               FROM lab_sessions s $where GROUP BY 1 ORDER BY 1",
            $params,
        );

        $series = [];
        foreach ($runs as $r) {
            $series[$r['b']] ??= self::emptyBucket($r['b']);
            $state = in_array($r['status'], self::RUN_STATES, true) ? $r['status'] : 'in_progress';
            $series[$r['b']][$state] += (int) $r['n'];
            $series[$r['b']]['runs'] += (int) $r['n'];
        }
        foreach ($recs as $r) {
            $series[$r['b']] ??= self::emptyBucket($r['b']);
            $series[$r['b']]['recordings'] = (int) $r['n'];
            $series[$r['b']]['bytes'] = (int) $r['bytes'];
        }
        ksort($series);

        [$where, $params] = self::where('e.created_at', $from, $to);
        $people = (int) $this->db->fetchOne("SELECT COUNT(DISTINCT e.user_id) FROM quest_enrollments e $where", $params);
        $totals = ['runs' => 0, 'recordings' => 0, 'bytes' => 0, 'participants' => $people] + array_fill_keys(self::RUN_STATES, 0);
        foreach ($series as $s) {
            foreach (['runs', 'recordings', 'bytes', ...self::RUN_STATES] as $k) {
                $totals[$k] += (int) $s[$k];
            }
        }

        return ['bucket' => $bucket, 'series' => array_values(self::fill($series, $bucket, $range, $now)), 'totals' => $totals];
    }

    /**
     * Runs per quest in the range: started, how they stand, median time to a received completion.
     *
     * @return list<array<string, mixed>>
     */
    public function byQuest(TimeRange $range): array
    {
        [$from, $to] = $range->sql();
        [$where, $params] = self::where('e.created_at', $from, $to);

        return array_map(static fn (array $r) => [
            'quest_id' => $r['quest_id'], 'quest' => $r['quest'],
            'started' => (int) $r['started'], 'completed' => (int) $r['completed'], 'in_progress' => (int) $r['in_progress'],
            'failed' => (int) $r['failed'], 'abandoned' => (int) $r['abandoned'], 'participants' => (int) $r['participants'],
            'median_seconds' => $r['median_seconds'] !== null ? (float) $r['median_seconds'] : null,
        ], $this->db->fetchAllAssociative(
            "SELECT q.id::text AS quest_id, q.name AS quest, COUNT(*) AS started,
                    COUNT(*) FILTER (WHERE e.status = 'completed') AS completed,
                    COUNT(*) FILTER (WHERE e.status = 'in_progress') AS in_progress,
                    COUNT(*) FILTER (WHERE e.status = 'failed') AS failed,
                    COUNT(*) FILTER (WHERE e.status = 'abandoned') AS abandoned,
                    COUNT(DISTINCT e.user_id) AS participants,
                    percentile_cont(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (e.completion_received_at - e.created_at)))
                        FILTER (WHERE e.status = 'completed' AND e.completion_received_at IS NOT NULL) AS median_seconds
               FROM quest_enrollments e JOIN quests q ON q.id = e.quest_id $where
              GROUP BY q.id, q.name ORDER BY started DESC",
            $params,
        ));
    }

    /**
     * Phones seen in the range (by a run they started), grouped by platform and model.
     *
     * @return list<array{platform: string, model: string, phones: int, runs: int}>
     */
    public function phonesByModel(TimeRange $range): array
    {
        [$from, $to] = $range->sql();
        [$where, $params] = self::where('e.created_at', $from, $to);

        return array_map(static fn (array $r) => [
            'platform' => (string) $r['platform'], 'model' => (string) $r['model'], 'phones' => (int) $r['phones'], 'runs' => (int) $r['runs'],
        ], $this->db->fetchAllAssociative(
            "SELECT h.platform, COALESCE(NULLIF(concat_ws(' ', h.manufacturer, h.model), ''), h.machine, 'unknown') AS model,
                    COUNT(DISTINCT h.id) AS phones, COUNT(e.id) AS runs
               FROM quest_enrollments e JOIN handsets h ON h.id = e.handset_id $where
              GROUP BY 1, 2 ORDER BY phones DESC, runs DESC",
            $params,
        ));
    }

    /** @return array{0: string, 1: array<string, string>} */
    private static function where(string $column, ?string $from, ?string $to): array
    {
        $clauses = [];
        $params = [];
        if ($from !== null) {
            $clauses[] = "$column >= :from";
            $params['from'] = $from;
        }
        if ($to !== null) {
            $clauses[] = "$column < :to";
            $params['to'] = $to;
        }

        return [$clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses), $params];
    }

    /** @return array<string, int|string> */
    private static function emptyBucket(string $b): array
    {
        return ['at' => $b, 'runs' => 0, 'recordings' => 0, 'bytes' => 0] + array_fill_keys(self::RUN_STATES, 0);
    }

    /**
     * Empty buckets are zero, not missing, so a quiet day shows as a gap on the axis rather than
     * two busy days drawn side by side. Capped at 400 buckets.
     *
     * @param array<string, array<string, int|string>> $series
     * @return array<string, array<string, int|string>>
     */
    private static function fill(array $series, string $bucket, TimeRange $range, \DateTimeImmutable $now): array
    {
        $firstKey = array_key_first($series);
        $start = $range->from ?? ($firstKey !== null ? new \DateTimeImmutable($firstKey) : null);
        if ($start === null) {
            return $series;
        }
        $end = $range->to ?? $now;
        $step = $bucket === 'hour' ? 'PT1H' : 'P1D';
        $cursor = $bucket === 'hour'
            ? $start->setTimezone(new \DateTimeZone('UTC'))->setTime((int) $start->format('H'), 0)
            : $start->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $out = [];
        for ($i = 0; $cursor < $end && $i < 400; $i++, $cursor = $cursor->add(new \DateInterval($step))) {
            $key = $cursor->format('Y-m-d\TH:00:00\Z');
            $out[$key] = $series[$key] ?? self::emptyBucket($key);
        }

        return $out + $series;
    }
}
