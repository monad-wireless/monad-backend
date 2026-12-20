<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Quest;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * IP-187: the draw gives an account a route it has completed the fewest times.
 *
 * Pure entity behaviour, so no database. The history is passed in as the realised
 * routes of the account's counted runs; which runs count is the repository's rule
 * and has its own test against PostgreSQL.
 */
final class QuestRouteDrawTest extends TestCase
{
    /** @return list<list<string>> twelve routes of two keys */
    private static function pool(): array
    {
        $routes = [];
        for ($i = 1; $i <= 12; ++$i) {
            $routes[] = [sprintf('MONAD-FP-%02d', $i), sprintf('MONAD-FP-%02d', $i + 12)];
        }

        return $routes;
    }

    private static function quest(): Quest
    {
        return (new Quest())->setRoutePolicy(['mode' => 'pool', 'routes' => self::pool()]);
    }

    public function testNoHistoryDrawsFromTheWholePool(): void
    {
        $quest = self::quest();
        $seen = [];
        $randomizer = new Randomizer(new Mt19937(7));
        for ($i = 0; $i < 400; ++$i) {
            $seen[json_encode($quest->drawRoute([], $randomizer))] = true;
        }

        // 400 uniform draws miss one of 12 routes with probability below 1e-13.
        self::assertCount(12, $seen);
    }

    public function testDrawsOnlyAmongTheLeastWalkedRoutes(): void
    {
        $pool = self::pool();
        $walked = array_slice($pool, 0, 10);
        $quest = self::quest();
        $randomizer = new Randomizer(new Mt19937(3));

        for ($i = 0; $i < 50; ++$i) {
            self::assertContains($quest->drawRoute($walked, $randomizer), [$pool[10], $pool[11]]);
        }
    }

    public function testTwelveDrawsCoverTwelveRoutes(): void
    {
        $quest = self::quest();
        $randomizer = new Randomizer(new Mt19937(11));
        $walked = [];
        for ($i = 0; $i < 12; ++$i) {
            $walked[] = $quest->drawRoute($walked, $randomizer);
        }

        self::assertCount(12, array_unique(array_map('json_encode', $walked)));
    }

    public function testCountsStayWithinOneOverThirtyDraws(): void
    {
        $quest = self::quest();
        $randomizer = new Randomizer(new Mt19937(5));
        $walked = [];
        for ($i = 0; $i < 30; ++$i) {
            $walked[] = $quest->drawRoute($walked, $randomizer);
            $counts = array_count_values(array_map('json_encode', $walked));
            $fewest = count($counts) < 12 ? 0 : min($counts);
            self::assertLessThanOrEqual(1, max($counts) - $fewest, 'after draw ' . ($i + 1));
        }

        // 30 runs over 12 routes: six routes with 3 runs, six with 2.
        $counts = array_count_values(array_map('json_encode', $walked));
        sort($counts);
        self::assertSame([2, 2, 2, 2, 2, 2, 3, 3, 3, 3, 3, 3], $counts);
    }

    public function testAWalkedRouteOutsideThePoolIsIgnored(): void
    {
        $pool = self::pool();
        // A route of an earlier pool, and a pool route walked in the reverse order.
        $walked = [['MONAD-FP-90', 'MONAD-FP-91'], array_reverse($pool[0])];
        $quest = self::quest();
        $randomizer = new Randomizer(new Mt19937(2));
        $seen = [];
        for ($i = 0; $i < 400; ++$i) {
            $seen[json_encode($quest->drawRoute($walked, $randomizer))] = true;
        }

        self::assertCount(12, $seen);
    }

    public function testKeysAreComparedAsStrings(): void
    {
        $quest = (new Quest())->setRoutePolicy(['mode' => 'pool', 'routes' => [[1, 2], [3, 4]]]);

        // The stored route of a run is a list of strings, the pool here holds integers.
        self::assertSame(['3', '4'], $quest->drawRoute([['1', '2']]));
    }

    public function testAFixedQuestDrawsNothing(): void
    {
        $walked = [self::pool()[0]];

        self::assertNull((new Quest())->drawRoute($walked));
        self::assertNull((new Quest())->setRoutePolicy(['mode' => 'fixed'])->drawRoute($walked));
        self::assertFalse((new Quest())->drawsFromRoutePool());
        self::assertTrue(self::quest()->drawsFromRoutePool());
    }
}
