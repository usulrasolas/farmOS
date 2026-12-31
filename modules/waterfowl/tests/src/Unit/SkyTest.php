<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\farm_waterfowl\EggArt;
use Drupal\farm_waterfowl\Sky;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the moon, the length of the day and the egg that cracks.
 */
#[Group('farm')]
class SkyTest extends UnitTestCase {

  /**
   * Moons whose times are known, mostly from eclipses.
   */
  public static function moons(): array {
    return [
      'solar eclipse of April 2024' => ['2024-04-08 18:21 UTC', 0.0, 'new'],
      'lunar eclipse of March 2025' => ['2025-03-14 06:55 UTC', 0.5, 'full'],
      'solar eclipse of August 2026' => ['2026-08-12 17:37 UTC', 0.0, 'new'],
      'lunar eclipse of March 2026' => ['2026-03-03 11:38 UTC', 0.5, 'full'],
      'a week after a new moon' => ['2026-08-20 02:46 UTC', 0.25, 'waxing'],
      'a week after a full moon' => ['2026-03-11 09:38 UTC', 0.75, 'waning'],
    ];
  }

  /**
   * The mean moon is less than a day off, which is a thirtieth of its round.
   */
  #[DataProvider('moons')]
  public function testMoon(string $time, float $age, string $phase): void {
    $found = Sky::moon((int) strtotime($time));
    $difference = abs($found - $age);
    $this->assertLessThan(1 / 29.5, min($difference, 1 - $difference));
    $this->assertSame($phase, Sky::phase((int) strtotime($time)));
  }

  /**
   * The length of the day at a known place, to a few minutes.
   */
  public function testDayLength(): void {
    date_default_timezone_set('America/Chicago');
    // Chicago: 15 h 14 min on the longest day, and 9 h 8 min on the shortest.
    $this->assertEqualsWithDelta(15.23, Sky::hours('2026-06-21', 41.88, -87.63), 0.1);
    $this->assertEqualsWithDelta(9.13, Sky::hours('2026-12-21', 41.88, -87.63), 0.1);
    // Beyond the polar circle the sun can stay up, or down.
    $this->assertSame(24.0, Sky::hours('2026-06-21', 78.2, 15.6));
    $this->assertSame(0.0, Sky::hours('2026-12-21', 78.2, 15.6));
  }

  /**
   * An egg cracks more as its day comes near.
   */
  public function testEgg(): void {
    $this->assertSame([0, 0, 1, 1, 2, 3, 3], array_map(EggArt::cracks(...), [20, 4, 3, 2, 1, 0, -2]));
  }

  /**
   * Raids that are spread evenly say nothing, and those on dark nights do.
   */
  public function testUneven(): void {
    $this->assertSame(0.0, Sky::uneven([5, 5, 5, 5]));
    // (14 − 5)² ÷ 5 + 3 × (2 − 5)² ÷ 5 = 16.2 + 5.4.
    $this->assertEqualsWithDelta(21.6, Sky::uneven([14, 2, 2, 2]), 1e-9);
    $this->assertNull(Sky::uneven([4, 0, 0, 0]));
  }

}
