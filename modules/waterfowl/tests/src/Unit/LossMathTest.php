<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\farm_waterfowl\HatchMath;
use Drupal\farm_waterfowl\LossMath;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests when deaths are unusual, and how many eggs to set.
 */
#[Group('farm')]
class LossMathTest extends UnitTestCase {

  /**
   * The limit is the first number that chance gives less than once in 100.
   */
  public function testLimit(): void {
    // By hand for 0.5: P(X ≥ 3) = 1 − e^−0.5 × 1.625 = 0.0144, and
    // P(X ≥ 4) = 0.0144 − e^−0.5 × 0.5³ ÷ 6 = 0.0018.
    $this->assertSame(4, LossMath::limit(0.5));
    // From a table of the Poisson distribution: P(X ≥ 5) = 0.0037 for 1, and
    // P(X ≥ 6) = 0.0166 and P(X ≥ 7) = 0.0045 for 2.
    $this->assertSame(5, LossMath::limit(1));
    $this->assertSame(7, LossMath::limit(2));
    // One death is never a warning, also when there were none before.
    $this->assertSame(2, LossMath::limit(0));
    // Large numbers don't run out of precision: about 1000 + 2.33 × √1000.
    $this->assertEqualsWithDelta(1074, LossMath::limit(1000), 3);
  }

  /**
   * The eggs to set are the fewest whose cautious forecast is enough.
   */
  public function testNeeded(): void {
    foreach ([[12, 230, 300], [12, 73, 100], [1, 20, 30], [40, 734, 1000]] as [$young, $hatched, $of]) {
      $eggs = HatchMath::needed($young, $hatched, $of);
      $this->assertGreaterThanOrEqual($young, HatchMath::forecast($eggs, $hatched, $of)['cautious']);
      $this->assertLessThan($young, HatchMath::forecast($eggs - 1, $hatched, $of)['cautious']);
    }
    // With p = 0.734 and many eggs before: 23p − 2√(23p(1 − p)) = 12.6, and 22
    // eggs give 12.0, which is just enough without what isn't known about p.
    $this->assertSame(22, HatchMath::needed(12, 734000, 1000000));
    // Too few eggs before to go by, or a rate that can't promise any.
    $this->assertNull(HatchMath::needed(12, 20, 29));
    $this->assertNull(HatchMath::needed(12, 0, 30));
  }

}
