<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\farm_waterfowl\EggMath;
use Drupal\farm_waterfowl\HoldMath;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests when the eggs of a flock dropped enough to say so.
 */
#[Group('farm')]
class EggMathTest extends UnitTestCase {

  /**
   * Put numbers on the days before today, with the newest last.
   */
  protected function days(array $eggs, string $today = '2027-01-20'): array {
    $days = [];
    foreach (array_reverse($eggs) as $back => $number) {
      if ($number !== NULL) {
        $days[HoldMath::addDays($today, -1 - $back)] = $number;
      }
    }
    return $days;
  }

  /**
   * Test the limit m − 2s√(1/3 + 1/14), worked out by hand.
   */
  public function testLimit(): void {
    // Seven days of 38 and seven of 42: m = 40, s = √(14 · 4 ÷ 13) = 2.0755.
    // The limit is 40 − 2 · 2.0755 · √(1/3 + 1/14) = 37.359.
    $before = [38, 42, 38, 42, 38, 42, 38, 42, 38, 42, 38, 42, 38, 42];
    $this->assertNull(EggMath::drop($this->days([...$before, 37, 38, 38]), '2027-01-20'));
    $drop = EggMath::drop($this->days([...$before, 37, 37, 38]), '2027-01-20');
    $this->assertEqualsWithDelta(37.333, $drop['recent'], 0.001);
    $this->assertEqualsWithDelta(40, $drop['before'], 0.001);
    // Today isn't over, so it doesn't count.
    $this->assertNull(EggMath::drop($this->days([...$before, 40, 40, 40]) + ['2027-01-20' => 1], '2027-01-20'));
  }

  /**
   * Test that gaps are left out and that few entries say nothing.
   */
  public function testGaps(): void {
    $before = [40, 41, 39, NULL, 40, 41, 39, NULL, 40, 40];
    $this->assertNotNull(EggMath::drop($this->days([...$before, 20, NULL, 21, 20]), '2027-01-20'));
    // The last three entries are too far apart to be about now.
    $this->assertNull(EggMath::drop($this->days([...$before, 20, NULL, 21, NULL, NULL, 20]), '2027-01-20'));
    $this->assertNull(EggMath::drop($this->days([40, 41, 39, 40, 41, 39, 20, 21, 20]), '2027-01-20'));
    $this->assertNull(EggMath::drop([], '2027-01-20'));
    // Less than one egg a day isn't worth a line, however steady they lay.
    $this->assertNull(EggMath::drop($this->days([2, 2, 2, 2, 2, 2, 2, 2, 2, 1, 2]), '2027-01-20'));
  }

}
