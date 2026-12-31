<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\farm_waterfowl\EggMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how many eggs a flock can have laid.
 */
#[Group('farm')]
class EggLimitTest extends UnitTestCase {

  /**
   * A bird lays one egg a day at most, so B birds lay B × g in g days.
   */
  #[DataProvider('limits')]
  public function testLimit(int $birds, ?string $last, string $day, ?int $limit): void {
    $this->assertSame($limit, EggMath::limit($birds, $last, $day));
  }

  /**
   * Birds, the day of the last entry, the day of this one, and the limit.
   */
  public static function limits(): array {
    return [
      'every day' => [44, '2027-01-01', '2027-01-02', 44],
      'three days, over the end of a year' => [44, '2026-12-30', '2027-01-02', 132],
      'the clock changed in between' => [10, '2027-03-13', '2027-03-15', 20],
      'the first entry ever' => [44, NULL, '2027-01-02', 44],
      'birds that were never entered' => [0, '2027-01-01', '2027-01-02', NULL],
    ];
  }

}
