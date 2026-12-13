<?php

declare(strict_types=1);

namespace App\Tests\Quest\Live;

use App\Quest\Live\Guidance\Fingerprints;
use App\Quest\Live\Guidance\PositionGuide;
use App\Quest\Live\Guidance\RadioModel;
use PHPUnit\Framework\TestCase;

/** The PHP port against `fingerprint_blend.py` on real Open Day stops and scans. */
final class FingerprintsTest extends TestCase
{
    private const NODES = ['monad91' => [0.0, 0.0], 'monad92' => [20.0, 0.0], 'monad93' => [20.0, 20.0], 'monad94' => [0.0, 20.0], 'monad95' => [10.0, 10.0]];
    private const CARDS = ['a' => [2.0, 2.0], 'b' => [18.0, 2.0], 'c' => [18.0, 18.0], 'd' => [2.0, 18.0], 'e' => [10.0, 4.0]];

    /** @var array<string, mixed> */
    private array $doc;

    protected function setUp(): void
    {
        $this->doc = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/live/fingerprints.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testTheConstantsAreThePythonOnes(): void
    {
        self::assertSame((float) $this->doc['tau_db'], Fingerprints::TAU_DB);
        self::assertSame($this->doc['min_common_nodes'], Fingerprints::MIN_COMMON_NODES);
        self::assertSame($this->doc['min_cards'], Fingerprints::MIN_CARDS);
    }

    public function testItMatchesAndBlendsWhereThePythonSideDoes(): void
    {
        $fingerprints = new Fingerprints($this->stops());
        $matched = 0;
        foreach ($this->doc['cases'] as $i => $case) {
            $live = array_map('floatval', $case['live']);
            $fix = [(float) $case['fix'][0], (float) $case['fix'][1]];
            $match = $fingerprints->match($live);
            $blend = $fingerprints->blend($live, $fix);
            if ($case['match'] === null) {
                self::assertNull($match, "case $i");
                self::assertNull($blend, "case $i");
                continue;
            }
            ++$matched;
            self::assertNotNull($match, "case $i");
            self::assertSame($case['match']['card'], $match['card'], "case $i card");
            self::assertEqualsWithDelta($case['match']['alpha'], $match['alpha'], 1e-9, "case $i alpha");
            self::assertEqualsWithDelta($case['match']['position'][0], $match['position'][0], 1e-9, "case $i x");
            self::assertEqualsWithDelta($case['match']['position'][1], $match['position'][1], 1e-9, "case $i y");
            self::assertNotNull($blend, "case $i");
            self::assertEqualsWithDelta($case['blend'][0], $blend['position'][0], 1e-9, "case $i blend x");
            self::assertEqualsWithDelta($case['blend'][1], $blend['position'][1], 1e-9, "case $i blend y");
        }
        self::assertGreaterThan(10, $matched, 'the fixture exercises the match');
    }

    public function testThePhonesOwnPowerCancels(): void
    {
        $a = ['monad91' => -60.0, 'monad92' => -70.0, 'monad93' => -75.0, 'monad94' => -66.0];
        $louder = array_map(static fn (float $v): float => $v + 7.0, $a);

        self::assertEqualsWithDelta(0.0, Fingerprints::mismatch($a, $louder), 1e-12);
        self::assertNull(Fingerprints::mismatch($a, array_slice($louder, 0, 3, true)), 'three shared nodes say nothing');
    }

    public function testAMatchPullsTheFixTowardsItsCard(): void
    {
        $fingerprints = new Fingerprints($this->modelStops(array_keys(self::CARDS)));

        // Heard as at card a, 8 dB quieter, while the fix says the middle of the room.
        $blend = $fingerprints->blend(array_map(static fn (float $v): float => $v - 8.0, self::pattern(2.0, 2.0)), [10.0, 10.0]);
        self::assertNotNull($blend);
        self::assertSame('a', $blend['card']);
        self::assertGreaterThan(0.5, $blend['alpha']);
        self::assertLessThan(hypot(10.0 - 2.0, 10.0 - 2.0) * 0.5, hypot($blend['position'][0] - 2.0, $blend['position'][1] - 2.0));
    }

    public function testFewerThanFiveCardsSayNothing(): void
    {
        // With stops at one card its weight would always be 1 and every estimate would snap to it.
        $fingerprints = new Fingerprints($this->modelStops(['a', 'b', 'c', 'd']));

        self::assertNull($fingerprints->match(self::pattern(2.0, 2.0)));
        self::assertNull($fingerprints->blend(self::pattern(2.0, 2.0), [10.0, 10.0]));
    }

    public function testNoStopsLeaveThePositionGuideAsItWas(): void
    {
        $model = new RadioModel(self::NODES);
        $heard = self::pattern(2.5, 3.0);
        $observations = $model->observations(array_map(
            static fn (string $node, float $rssi): array => ['node' => $node, 'rssi' => $rssi],
            array_keys($heard),
            array_values($heard),
        ));

        $plain = (new PositionGuide())->hint($model, $observations, [2.0, 2.0], [], false);
        $empty = (new PositionGuide(4.0, new Fingerprints([]), $heard))->hint($model, $observations, [2.0, 2.0], [], false);
        self::assertNotNull($plain);
        self::assertNotNull($empty);
        self::assertSame($plain->position, $empty->position);
        self::assertNull($empty->fix);
        self::assertNull($empty->alpha);

        $taught = (new PositionGuide(4.0, new Fingerprints($this->modelStops(array_keys(self::CARDS))), $heard))
            ->hint($model, $observations, [2.0, 2.0], [], false);
        self::assertNotNull($taught);
        self::assertSame('a', $taught->matched);
        self::assertSame($plain->position, $taught->fix, 'the unblended fix is kept for the log');
        self::assertNotNull($taught->alpha);
    }

    /** What the five nodes would hear from a phone at (x, y), in the engine's default model. */
    private static function pattern(float $x, float $y): array
    {
        $out = [];
        foreach (self::NODES as $node => [$nx, $ny]) {
            $out[$node] = -62.11 - 12.15 * log10(max(0.5, hypot($x - $nx, $y - $ny)));
        }

        return $out;
    }

    /**
     * @param list<string> $cards
     * @return list<array{target: string, x: float, y: float, medians: array<string, float>}>
     */
    private function modelStops(array $cards): array
    {
        return array_map(static fn (string $c): array => [
            'target' => $c, 'x' => self::CARDS[$c][0], 'y' => self::CARDS[$c][1], 'medians' => self::pattern(...self::CARDS[$c]),
        ], $cards);
    }

    /** @return list<array{target: string, x: float, y: float, medians: array<string, float>}> */
    private function stops(): array
    {
        return array_map(static fn (array $s): array => [
            'target' => (string) $s['target'], 'x' => (float) $s['x'], 'y' => (float) $s['y'],
            'medians' => array_map('floatval', $s['medians']),
        ], $this->doc['stops']);
    }
}
