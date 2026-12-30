<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\farm_waterfowl\HatchMath;
use Drupal\farm_waterfowl\StockMath;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how much is left, and how many young to expect, worked out by hand.
 */
#[Group('farm')]
class StockMathTest extends UnitTestCase {

  /**
   * A day without an entry ate as much as the others.
   */
  public function testFeed(): void {
    // 10 lb on two of four days is 40 lb in all. 100 − 40 = 60 lb, 6 days.
    $fed = ['2027-01-01' => 10, '2027-01-03' => 10];
    $this->assertSame(['left' => 60.0, 'days' => 6.0], StockMath::feed(100, $fed, '2027-01-01', '2027-01-05'));
    // Today counts once it has an entry.
    $this->assertSame(['left' => 50.0, 'days' => 5.0], StockMath::feed(100, $fed + ['2027-01-05' => 10], '2027-01-01', '2027-01-05'));
    $this->assertSame(['left' => 0.0, 'days' => 0.0], StockMath::feed(10, $fed, '2027-01-01', '2027-01-05'));
    $this->assertSame(['left' => 100.0, 'days' => NULL], StockMath::feed(100, [], '2027-01-01', '2027-01-05'));
  }

  /**
   * The range follows from the spread of a share of the eggs.
   */
  public function testForecast(): void {
    // With 79 of 98 hatched p = 80 ÷ 100. For 20 eggs, 16 are expected, and
    // √(20 · 0.8 · 0.2 · (1 + 20/98)) = 1.963, so count on 16 − 3.93 = 12.
    $this->assertSame(['expected' => 16, 'cautious' => 12], HatchMath::forecast(20, 79, 98));
    $this->assertSame(['expected' => 0, 'cautious' => 0], HatchMath::forecast(0, 79, 98));
    $this->assertSame(['expected' => 1, 'cautious' => 0], HatchMath::forecast(1, 79, 98));
    // Too few eggs were set before to say anything.
    $this->assertNull(HatchMath::forecast(20, 20, 29));
  }

}
