<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\farm_waterfowl\HoldMath;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the days of a hold, against examples that can be checked by hand.
 *
 * The numbers of days are made up. None of them belongs to a medicine.
 */
#[Group('farm')]
class HoldMathTest extends UnitTestCase {

  /**
   * The last day of the hold is the day of the last dose plus the days to wait.
   */
  public function testUntil(): void {
    $this->assertSame('2027-01-12', HoldMath::until('2027-01-02', 10));
    // Over the end of a year, and over a leap day.
    $this->assertSame('2027-01-03', HoldMath::until('2026-12-30', 4));
    $this->assertSame('2028-03-01', HoldMath::until('2028-02-28', 2));
    // Zero days still holds the day of the last dose.
    $this->assertSame('2027-01-02', HoldMath::until('2027-01-02', 0));
  }

  /**
   * The full wait is over at any time of the first day that is free.
   */
  public function testNeverShort(): void {
    foreach ([0, 1, 10] as $days) {
      foreach (['00:00:00', '23:59:59'] as $time) {
        $safe = strtotime("2027-01-02 $time UTC") + $days * 86400;
        $free = strtotime(HoldMath::addDays(HoldMath::until('2027-01-02', $days), 1) . ' 00:00:00 UTC');
        $this->assertGreaterThan($safe, $free);
        $this->assertLessThanOrEqual(86400, $free - $safe);
      }
    }
  }

  /**
   * What isn't known keeps the hold open.
   */
  public function testOpen(): void {
    $this->assertNull(HoldMath::until(NULL, 10));
    $this->assertNull(HoldMath::until('2027-01-02', NULL));
  }

  /**
   * Clearing ends a hold the day before, and never makes it longer.
   */
  public function testCleared(): void {
    $this->assertSame('2027-01-04', HoldMath::until('2027-01-02', 10, '2027-01-05'));
    $this->assertSame('2027-01-04', HoldMath::until(NULL, NULL, '2027-01-05'));
    $this->assertSame('2027-01-12', HoldMath::until('2027-01-02', 10, '2027-02-01'));
  }

  /**
   * Two runs of days overlap if each starts before the other one ends.
   */
  public function testOverlaps(): void {
    $hold = ['2027-01-02', '2027-01-12'];
    $this->assertTrue(HoldMath::overlaps('2027-01-12', '2027-01-20', ...$hold));
    $this->assertTrue(HoldMath::overlaps('2026-12-01', '2027-01-02', ...$hold));
    $this->assertFalse(HoldMath::overlaps('2027-01-13', '2027-01-20', ...$hold));
    $this->assertFalse(HoldMath::overlaps('2026-12-01', '2027-01-01', ...$hold));
    $this->assertTrue(HoldMath::overlaps('2030-01-01', '2030-01-01', '2027-01-02', NULL));
    // Cleared on the day it started, so no day is held.
    $this->assertFalse(HoldMath::overlaps('2026-12-01', '2027-02-01', '2027-01-02', '2027-01-01'));
  }

}
