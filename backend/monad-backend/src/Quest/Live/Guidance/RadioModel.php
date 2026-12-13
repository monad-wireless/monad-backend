<?php

declare(strict_types=1);

namespace App\Quest\Live\Guidance;

/**
 * The floor's radio model: where the nodes are and how the signal falls off.
 *
 * A port of `monad_knowledge/web/lab_atlas.py` (`trilaterate_free_power`, `weighted_centroid`), kept
 * in step by a fixture that the Python side computed (`tests/fixtures/live/radio-model.json`, key
 * `position_free_power`). The defaults are the floor atlas fit of `fiit-ground-0`: P0 -62.11 dBm,
 * exponent 1.215, from one walk with one phone.
 *
 * Since 2026-12-13 `locate` also solves for the phone's own power offset against that model. Before,
 * every phone was assumed to transmit like the walk's phone; on the Open Day (2026-12-11) quieter
 * Android phones were then placed a median 10.1 m from the card they scanned, and with the offset free
 * 2.6 m (replay of the engine's 4 s windows, study `2026-12-11-open-day-radio-hunt` in monad-knowledge).
 */
final class RadioModel
{
    public const DEFAULT_P0_DBM = -62.11;
    public const DEFAULT_EXPONENT = 1.215;
    /** Prior SD of a phone's power offset, dB (lab_atlas.FREE_POWER_PRIOR_SD_DB). */
    public const DEFAULT_POWER_SD_DB = 6.0;
    /** Robust scale of the dB residual (lab_atlas.FREE_POWER_ROBUST_DB). */
    private const ROBUST_DB = 3.0;
    private const MIN_DISTANCE_M = 0.5;
    /**
     * A free power lets a fix whose nodes all lie on one side slide outward ("far and loud" fits like
     * "near and quiet"), so positions beyond the nodes' bounding box widened by this margin are
     * penalised (lab_atlas.FREE_POWER_BOUND_MARGIN_M; every surveyed card of fiit-ground-0 is inside).
     */
    private const BOUND_MARGIN_M = 4.0;
    private const BOUND_SCALE_M = 1.0;

    /** @param array<string, array{0: float, 1: float}> $nodes lower-case node key to metres */
    public function __construct(
        public readonly array $nodes,
        public readonly float $p0 = self::DEFAULT_P0_DBM,
        public readonly float $exponent = self::DEFAULT_EXPONENT,
        public readonly float $powerSdDb = self::DEFAULT_POWER_SD_DB,
    ) {
    }

    /**
     * Node readings with a known position.
     *
     * @param list<array{node: string, rssi: float}> $medians
     * @return list<array{0: float, 1: float, 2: float}>
     */
    public function observations(array $medians): array
    {
        $out = [];
        foreach ($medians as $m) {
            $at = $this->nodes[strtolower($m['node'])] ?? null;
            if ($at !== null) {
                $out[] = [$at[0], $at[1], $m['rssi']];
            }
        }

        return $out;
    }

    /**
     * Robust position with the phone's power offset as a third unknown, or null below three nodes.
     *
     * @param list<array{0: float, 1: float, 2: float}> $observations
     * @return array{0: float, 1: float}|null
     */
    public function locate(array $observations): ?array
    {
        $fit = $this->fit($observations);

        return $fit === null ? null : [$fit[0], $fit[1]];
    }

    /**
     * Position and power offset `[x, y, offset_db]`: rssi_i = p0 + offset - 10 n log10(d_i), dB
     * residuals under a soft-L1 loss, a Gaussian prior (0, powerSdDb) on the offset, a quadratic
     * penalty beyond the widened node box, damped Gauss-Newton with a backtracking line search from
     * the weighted centroid and offset 0.
     *
     * @param list<array{0: float, 1: float, 2: float}> $observations
     * @return array{0: float, 1: float, 2: float}|null
     */
    public function fit(array $observations): ?array
    {
        if (count($observations) < 3) {
            return null;
        }
        [$qx, $qy] = self::centroid($observations);
        $b = 0.0;
        $here = $this->cost($observations, $qx, $qy, $b);
        $damping = 1e-3;
        $c2 = self::ROBUST_DB * self::ROBUST_DB;
        $prior = 1.0 / ($this->powerSdDb * $this->powerSdDb);
        for ($i = 0; $i < 60; ++$i) {
            $m = [[0.0, 0.0, 0.0], [0.0, 0.0, 0.0], [0.0, 0.0, 0.0]];
            $g = [0.0, 0.0, 0.0];
            foreach ($this->residuals($observations, $qx, $qy, $b) as [$r, $jx, $jy]) {
                $w = 1.0 / sqrt(1.0 + $r * $r / $c2);
                $j = [$jx, $jy, -1.0];
                for ($a = 0; $a < 3; ++$a) {
                    $g[$a] += $w * $j[$a] * $r;
                    for ($e = 0; $e < 3; ++$e) {
                        $m[$a][$e] += $w * $j[$a] * $j[$e];
                    }
                }
            }
            $m[2][2] += $prior;
            $g[2] += $b * $prior;
            [$ox, $oy] = $this->outside($qx, $qy);
            $s2 = self::BOUND_SCALE_M * self::BOUND_SCALE_M;
            if ($ox !== 0.0) {
                $m[0][0] += 1.0 / $s2;
                $g[0] += $ox / $s2;
            }
            if ($oy !== 0.0) {
                $m[1][1] += 1.0 / $s2;
                $g[1] += $oy / $s2;
            }
            for ($a = 0; $a < 3; ++$a) {
                $m[$a][$a] *= 1.0 + $damping;
            }
            $step = self::solve3($m, $g);
            if ($step === null) {
                break;
            }

            $scale = 1.0;
            $moved = false;
            for ($k = 0; $k < 8; ++$k) {
                $nx = $qx - $scale * $step[0];
                $ny = $qy - $scale * $step[1];
                $nb = $b - $scale * $step[2];
                $there = $this->cost($observations, $nx, $ny, $nb);
                if ($there < $here) {
                    [$qx, $qy, $b, $here] = [$nx, $ny, $nb, $there];
                    $moved = true;
                    break;
                }
                $scale *= 0.4;
            }
            if (!$moved) {
                $damping *= 8.0;
                if ($damping > 1e6) {
                    break;
                }
                continue;
            }
            $damping = max($damping * 0.4, 1e-6);
            if (hypot($scale * $step[0], $scale * $step[1]) < 1e-4 && abs($scale * $step[2]) < 1e-3) {
                break;
            }
        }

        return [$qx, $qy, $b];
    }

    /**
     * How unlike a point the present readings are, in dB. The handset's own power cancels, because
     * the mean difference is removed.
     *
     * @param list<array{0: float, 1: float, 2: float}> $observations
     */
    public function mismatch(array $observations, float $x, float $y): ?float
    {
        $n = count($observations);
        if ($n < 3) {
            return null;
        }
        $diffs = [];
        foreach ($observations as [$ox, $oy, $rssi]) {
            $diffs[] = $rssi - ($this->p0 - 10 * $this->exponent * log10(max(hypot($x - $ox, $y - $oy), 0.5)));
        }
        $mean = array_sum($diffs) / $n;

        return sqrt(array_sum(array_map(static fn (float $d): float => ($d - $mean) ** 2, $diffs)) / $n);
    }

    /**
     * @param list<array{0: float, 1: float, 2: float}> $observations
     * @return array{0: float, 1: float}
     */
    private static function centroid(array $observations): array
    {
        $total = $x = $y = 0.0;
        foreach ($observations as [$ox, $oy, $rssi]) {
            $w = 10 ** ($rssi / 20);
            $total += $w;
            $x += $w * $ox;
            $y += $w * $oy;
        }

        return [$x / $total, $y / $total];
    }

    /**
     * dB residual and its derivatives in x and y per node; the derivative in the offset is -1.
     *
     * @param list<array{0: float, 1: float, 2: float}> $observations
     * @return list<array{0: float, 1: float, 2: float}>
     */
    private function residuals(array $observations, float $x, float $y, float $b): array
    {
        $k = 10.0 * $this->exponent / log(10.0);
        $out = [];
        foreach ($observations as [$ox, $oy, $rssi]) {
            $dx = $x - $ox;
            $dy = $y - $oy;
            $dist = hypot($dx, $dy);
            if ($dist < self::MIN_DISTANCE_M) {
                $out[] = [$rssi - ($this->p0 + $b - 10.0 * $this->exponent * log10(self::MIN_DISTANCE_M)), 0.0, 0.0];
                continue;
            }
            $out[] = [
                $rssi - ($this->p0 + $b - 10.0 * $this->exponent * log10($dist)),
                $k * $dx / ($dist * $dist),
                $k * $dy / ($dist * $dist),
            ];
        }

        return $out;
    }

    /** @param list<array{0: float, 1: float, 2: float}> $observations */
    private function cost(array $observations, float $x, float $y, float $b): float
    {
        $c2 = self::ROBUST_DB * self::ROBUST_DB;
        $total = 0.0;
        foreach ($this->residuals($observations, $x, $y, $b) as [$r]) {
            $total += 2.0 * $c2 * (sqrt(1.0 + $r * $r / $c2) - 1.0);
        }

        [$ox, $oy] = $this->outside($x, $y);

        return $total + ($b / $this->powerSdDb) ** 2 + ($ox / self::BOUND_SCALE_M) ** 2 + ($oy / self::BOUND_SCALE_M) ** 2;
    }

    /**
     * Signed distance outside the nodes' bounding box widened by BOUND_MARGIN_M, per axis (0 inside).
     *
     * @return array{0: float, 1: float}
     */
    private function outside(float $x, float $y): array
    {
        $xs = array_map(static fn (array $p): float => (float) $p[0], array_values($this->nodes));
        $ys = array_map(static fn (array $p): float => (float) $p[1], array_values($this->nodes));
        $xmin = min($xs) - self::BOUND_MARGIN_M;
        $xmax = max($xs) + self::BOUND_MARGIN_M;
        $ymin = min($ys) - self::BOUND_MARGIN_M;
        $ymax = max($ys) + self::BOUND_MARGIN_M;

        return [$x - min(max($x, $xmin), $xmax), $y - min(max($y, $ymin), $ymax)];
    }

    /**
     * Solve the 3x3 system m s = g by Cramer's rule; null when it is singular.
     *
     * @param array<int, array<int, float>> $m
     * @param array<int, float> $g
     * @return array{0: float, 1: float, 2: float}|null
     */
    private static function solve3(array $m, array $g): ?array
    {
        $det = static fn (array $a): float => $a[0][0] * ($a[1][1] * $a[2][2] - $a[1][2] * $a[2][1])
            - $a[0][1] * ($a[1][0] * $a[2][2] - $a[1][2] * $a[2][0])
            + $a[0][2] * ($a[1][0] * $a[2][1] - $a[1][1] * $a[2][0]);
        $d = $det($m);
        if (abs($d) < 1e-12) {
            return null;
        }
        $out = [];
        for ($col = 0; $col < 3; ++$col) {
            $a = $m;
            for ($i = 0; $i < 3; ++$i) {
                $a[$i][$col] = $g[$i];
            }
            $out[] = $det($a) / $d;
        }

        return [$out[0], $out[1], $out[2]];
    }
}
