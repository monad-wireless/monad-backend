<?php

declare(strict_types=1);

namespace App\Quest\Live\Guidance;

/**
 * Stored stops at surveyed cards, matched against what the nodes hear now, and blended into the
 * position fix.
 *
 * A stop is the median RSSI per node over a phone's 30 s hold at a card. The match compares the
 * pattern over the nodes, not the levels: both vectors are demeaned over the nodes they share, so a
 * quiet phone and a loud one at the same card give the same pattern. Per card the closest stop
 * counts; the cards get the weights exp(-m² / 2τ²), and the estimate is
 *
 *     α · (weighted mean of the cards) + (1 − α) · position fix,   α = the largest weight.
 *
 * So a clear match pulls the fix towards its card, and a flat one leaves the fix alone.
 *
 * α is relative to the cards that have stops: with stops at one card it would always be 1 and every
 * estimate would snap to that card. So nothing is matched below MIN_CARDS matchable cards.
 *
 * A port of monad-knowledge study `2026-12-11-open-day-radio-hunt`, `fingerprint_blend.py`, pinned
 * by `tests/fixtures/live/fingerprints.json`. Replayed on the Open Day (references from other games
 * only): Android fixes moved closer by a median 0.36 m (95 % CI 0.23 to 0.45 m, 64 scans) where a
 * reference existed, iPhone no change detectable (66 scans, 6 runs).
 */
final class Fingerprints
{
    /** The static error at a standing phone (study `rssi_limits.py`), fixed before the replay. */
    public const TAU_DB = 2.1;
    public const MIN_COMMON_NODES = 4;
    /** An assumption: every Open Day replay match had 10 to 12 cards, so the gate changed no result. */
    public const MIN_CARDS = 5;

    /**
     * @param list<array{target: string, x: float, y: float, medians: array<string, float>}> $stops
     */
    public function __construct(private readonly array $stops)
    {
    }

    public function count(): int
    {
        return count($this->stops);
    }

    /**
     * Demeaned RMS difference over the nodes both vectors share, or null below four shared nodes.
     *
     * @param array<string, float> $a node => dBm
     * @param array<string, float> $b node => dBm
     */
    public static function mismatch(array $a, array $b): ?float
    {
        $common = array_keys(array_intersect_key($a, $b));
        $n = count($common);
        if ($n < self::MIN_COMMON_NODES) {
            return null;
        }
        $meanA = 0.0;
        $meanB = 0.0;
        foreach ($common as $k) {
            $meanA += $a[$k];
            $meanB += $b[$k];
        }
        $meanA /= $n;
        $meanB /= $n;
        $sum = 0.0;
        foreach ($common as $k) {
            $d = ($a[$k] - $meanA) - ($b[$k] - $meanB);
            $sum += $d * $d;
        }

        return sqrt($sum / $n);
    }

    /**
     * The weighted card position, its weight α and the best card, or null when fewer than MIN_CARDS
     * cards have a stop that shares four nodes with what is heard now.
     *
     * @param array<string, float> $live node => dBm
     * @return array{position: array{0: float, 1: float}, alpha: float, card: string}|null
     */
    public function match(array $live): ?array
    {
        $best = [];
        $at = [];
        foreach ($this->stops as $stop) {
            $m = self::mismatch($live, $stop['medians']);
            if ($m !== null && (!isset($best[$stop['target']]) || $m < $best[$stop['target']])) {
                $best[$stop['target']] = $m;
                $at[$stop['target']] = [$stop['x'], $stop['y']];
            }
        }
        if (count($best) < self::MIN_CARDS) {
            return null;
        }
        ksort($best);
        $weights = [];
        foreach ($best as $card => $m) {
            $weights[$card] = exp(-($m * $m) / (2 * self::TAU_DB * self::TAU_DB));
        }
        $total = array_sum($weights);
        $x = 0.0;
        $y = 0.0;
        $alpha = 0.0;
        $card = '';
        foreach ($weights as $c => $w) {
            $w /= $total;
            $x += $w * $at[$c][0];
            $y += $w * $at[$c][1];
            if ($w > $alpha) {
                $alpha = $w;
                $card = (string) $c;
            }
        }

        return ['position' => [$x, $y], 'alpha' => $alpha, 'card' => $card];
    }

    /**
     * The fix moved towards the match, or null when there is no match (the caller keeps the fix).
     *
     * @param array<string, float> $live node => dBm
     * @param array{0: float, 1: float} $fix
     * @return array{position: array{0: float, 1: float}, alpha: float, card: string}|null
     */
    public function blend(array $live, array $fix): ?array
    {
        $match = $this->match($live);
        if ($match === null) {
            return null;
        }
        $a = $match['alpha'];

        return [
            'position' => [$a * $match['position'][0] + (1 - $a) * $fix[0], $a * $match['position'][1] + (1 - $a) * $fix[1]],
            'alpha' => $a,
            'card' => $match['card'],
        ];
    }
}
