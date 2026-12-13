<?php

declare(strict_types=1);

namespace App\Quest\Live\Guidance;

/**
 * Estimates where the phone is and reports the distance to the goal.
 *
 * On the one registered walk (28 Aug 2026, halves cross-fitted) its "warmer / colder" was right 80 %
 * of the time when the true distance had changed by at least 1.5 m in 6 s.
 *
 * Since 2026-12-13, given stored stops (`Fingerprints`) and the node medians heard now, the fix is
 * blended towards the matching card before the distance is taken. Without stops it is unchanged.
 */
final class PositionGuide implements Guide
{
    private const FAR_METRES = 14.0;
    /**
     * Once in, a player must clearly leave before the zone is taken away again.
     *
     * 0.5 m since 2026-11-26 (was 1.5 m): on the first Radio hunt day the screen said "in zone" at 10 of
     * 22 wrong scans whose card was 4.1-7.3 m from the target, because the margin adds to the position
     * error (study notebooks/studies/2026-11-26-radio-hunt-first in monad-knowledge).
     */
    private const LEAVE_MARGIN = 0.5;

    /** @param array<string, float> $heard node => median dBm of the same window as the observations */
    public function __construct(
        private readonly float $zoneRadius = 4.0,
        private readonly ?Fingerprints $fingerprints = null,
        private readonly array $heard = [],
    ) {
    }

    public function key(): string
    {
        return 'position';
    }

    public function trendStep(): float
    {
        return 0.7;
    }

    public function hint(RadioModel $model, array $observations, array $target, array $others, bool $wasInZone): ?Hint
    {
        $fix = $model->locate($observations);
        if ($fix === null) {
            return null;
        }
        $blend = $this->fingerprints?->blend($this->heard, $fix);
        $at = $blend['position'] ?? $fix;
        $distance = hypot($at[0] - $target[0], $at[1] - $target[1]);

        return new Hint(
            closeness: 1.0 - min($distance, self::FAR_METRES) / self::FAR_METRES,
            measure: $distance,
            inZone: $distance <= $this->zoneRadius + ($wasInZone ? self::LEAVE_MARGIN : 0.0),
            position: $at,
            fix: $blend === null ? null : $fix,
            alpha: $blend['alpha'] ?? null,
            matched: $blend['card'] ?? null,
        );
    }
}
