<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\farm_waterfowl\HatchMath;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests for hatch rates, against examples that can be checked by hand.
 */
#[Group('farm')]
class HatchMathTest extends UnitTestCase {

  /**
   * Get the rates as percentages.
   */
  protected function percents(array ...$batches): array {
    return array_map(HatchMath::percent(...), array_values(HatchMath::rates(array_map(
      fn (array $batch) => array_combine(['eggs', 'clear', 'hatched'], $batch),
      $batches,
    ))));
  }

  /**
   * The worked example from the workflow spec.
   */
  public function testWorkedExample(): void {
    $this->assertSame(['90.0%', '85.2%', '76.7%'], $this->percents([300, 30, 230]));
    $rates = HatchMath::rates([['eggs' => 300, 'clear' => 30, 'hatched' => 230]]);
    $this->assertEqualsWithDelta($rates['of_set'], $rates['fertility'] * $rates['of_fertile'], 1e-12);
  }

  /**
   * Counts are added up before dividing, not averaged as percentages.
   */
  public function testTotals(): void {
    // 100 of 110 eggs. The average of 100% and 0% would be 50%.
    $this->assertSame(['100.0%', '90.9%', '90.9%'], $this->percents([100, 0, 100], [10, 0, 0]));
    $this->assertSame(['80.0%', '75.0%', '60.0%'], $this->percents([40, 10, 24], [10, 0, 6]));
  }

  /**
   * A batch that was not candled has no fertility, and doesn't distort it.
   */
  public function testNotCandled(): void {
    $this->assertSame(['–', '–', '50.0%'], $this->percents([10, NULL, 5]));
    $this->assertSame(['80.0%', '75.0%', '55.0%'], $this->percents([10, 2, 6], [10, NULL, 5]));
  }

  /**
   * Nothing is divided by zero.
   */
  public function testNothingToDivide(): void {
    $this->assertSame(['–', '–', '–'], $this->percents());
    $this->assertSame(['0.0%', '–', '0.0%'], $this->percents([10, 10, 0]));
  }

}
