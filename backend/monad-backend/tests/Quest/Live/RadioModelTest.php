<?php

declare(strict_types=1);

namespace App\Tests\Quest\Live;

use App\Quest\Live\Guidance\NoGuide;
use App\Quest\Live\Guidance\PatternGuide;
use App\Quest\Live\Guidance\PositionGuide;
use App\Quest\Live\Guidance\RadioModel;
use PHPUnit\Framework\TestCase;

/** The PHP port against `lab_atlas.py` on real windows of the 28 August walk. */
final class RadioModelTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $doc;
    private RadioModel $model;

    protected function setUp(): void
    {
        $this->doc = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/live/radio-model.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->model = new RadioModel($this->doc['nodes'], $this->doc['p0_dbm'], $this->doc['exponent']);
    }

    public function testItLocatesWhereThePythonSideDoes(): void
    {
        // lab_atlas.trilaterate_free_power on the same windows (fixture key position_free_power).
        self::assertGreaterThan(30, count($this->doc['cases']));
        self::assertSame(RadioModel::DEFAULT_POWER_SD_DB, (float) $this->doc['free_power_prior_sd_db']);
        foreach ($this->doc['cases'] as $i => $case) {
            $fit = $this->model->fit($this->model->observations($case['medians']));
            self::assertNotNull($fit);
            self::assertEqualsWithDelta($case['position_free_power'][0], $fit[0], 0.01, "case $i x");
            self::assertEqualsWithDelta($case['position_free_power'][1], $fit[1], 0.01, "case $i y");
            self::assertEqualsWithDelta($case['offset_free_power'], $fit[2], 0.05, "case $i offset");
            self::assertSame([$fit[0], $fit[1]], $this->model->locate($this->model->observations($case['medians'])));
        }
    }

    public function testAQuieterPhoneIsPlacedWhereALouderOneIs(): void
    {
        // The Open Day failure: Android phones read low at every node and the fixed model pushed them
        // outward (median 10.1 m from the scanned card, 2.6 m with the power free). Here the same
        // walk windows 8 dB quieter: the median fix moves by centimetres and the offset follows.
        $moves = [];
        foreach ($this->doc['cases'] as $case) {
            $observations = $this->model->observations($case['medians']);
            $quieter = array_map(static fn (array $o): array => [$o[0], $o[1], $o[2] - 8.0], $observations);
            $a = $this->model->fit($observations);
            $b = $this->model->fit($quieter);
            self::assertNotNull($a);
            self::assertNotNull($b);
            $moves[] = hypot($a[0] - $b[0], $a[1] - $b[1]);
            self::assertLessThan($a[2], $b[2]);
        }
        sort($moves);
        self::assertLessThan(0.3, $moves[intdiv(count($moves), 2)]);
        self::assertLessThan(8.0, max($moves));
    }

    public function testTheMismatchMatchesAndIgnoresTheHandsetsPower(): void
    {
        foreach ($this->doc['cases'] as $case) {
            $observations = $this->model->observations($case['medians']);
            self::assertEqualsWithDelta($case['mismatch_at_10_10'], $this->model->mismatch($observations, 10.0, 10.0), 1e-5);
            $louder = array_map(static fn (array $o): array => [$o[0], $o[1], $o[2] + 9.0], $observations);
            self::assertEqualsWithDelta($case['mismatch_at_10_10'], $this->model->mismatch($louder, 10.0, 10.0), 1e-5);
        }
    }

    public function testFewerThanThreeNodesSayNothing(): void
    {
        $two = [['node' => 'monad02', 'rssi' => -60.0], ['node' => 'monad03', 'rssi' => -70.0], ['node' => 'unknown', 'rssi' => -50.0]];
        $observations = $this->model->observations($two);

        self::assertCount(2, $observations);
        self::assertNull($this->model->locate($observations));
        self::assertNull((new PositionGuide())->hint($this->model, $observations, [1.0, 1.0], [], false));
        self::assertNull((new PatternGuide())->hint($this->model, $observations, [1.0, 1.0], [], false));
    }

    public function testThePositionGuideKeepsAZoneUntilThePlayerClearlyLeaves(): void
    {
        $observations = $this->model->observations($this->doc['cases'][0]['medians']);
        [$x, $y] = $this->doc['cases'][0]['position_free_power'];
        $guide = new PositionGuide(4.0);

        self::assertTrue($guide->hint($this->model, $observations, [$x + 3.0, $y], [], false)->inZone);
        self::assertFalse($guide->hint($this->model, $observations, [$x + 5.0, $y], [], false)->inZone);
        // Leave margin 0.5 m: a player already in keeps the zone up to 4.5 m and loses it beyond.
        self::assertFalse($guide->hint($this->model, $observations, [$x + 4.3, $y], [], false)->inZone);
        self::assertTrue($guide->hint($this->model, $observations, [$x + 4.3, $y], [], true)->inZone);
        self::assertFalse($guide->hint($this->model, $observations, [$x + 5.0, $y], [], true)->inZone);
        self::assertGreaterThan(
            $guide->hint($this->model, $observations, [$x + 10.0, $y], [], false)->closeness,
            $guide->hint($this->model, $observations, [$x + 2.0, $y], [], false)->closeness,
        );
    }

    public function testTheControlArmNeverHints(): void
    {
        $observations = $this->model->observations($this->doc['cases'][0]['medians']);

        self::assertNull((new NoGuide())->hint($this->model, $observations, [1.0, 1.0], [], false));
    }
}
