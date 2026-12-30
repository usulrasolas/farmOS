<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\farm_waterfowl\BandList;
use Drupal\farm_waterfowl\CountMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests for reading bands and for comparing counts.
 */
#[Group('farm')]
class BandListTest extends UnitTestCase {

  /**
   * Bands are read the way they are typed.
   */
  #[DataProvider('lists')]
  public function testParse(string $text, array $bands): void {
    $this->assertSame($bands, BandList::parse($text));
  }

  /**
   * What is typed, and the bands in it.
   */
  public static function lists(): array {
    return [
      'commas and lines' => ["17, 18;19\n\n 20 ,", ['17', '18', '19', '20']],
      'colors' => ['red  17, Blue 4', ['red 17', 'Blue 4']],
      'run' => ['9 to 11', ['9', '10', '11']],
      'run with color' => ['red 9 to 11', ['red 9', 'red 10', 'red 11']],
      'run with color twice' => ['red 9 to Red 10', ['red 9', 'red 10']],
      'leading zeros' => ['008..010', ['008', '009', '010']],
      'year in front' => ['26-08 to 10', ['26-08', '26-09', '26-10']],
      'dash is no run' => ['26-104', ['26-104']],
      'one bird' => ['5 to 5', ['5']],
      'twice' => ['5, 5', ['5', '5']],
      'nothing' => [" ,\n", []],
    ];
  }

  /**
   * Slips are refused.
   */
  public function testRefused(): void {
    foreach (['30 to 3' => '30 to 3', '1 to 301' => '', '1 to 200, 301 to 500' => ''] as $text => $message) {
      try {
        BandList::parse($text);
        $this->fail($text);
      }
      catch (\RangeException $e) {
        $this->assertSame($message, $e->getMessage());
      }
    }
    $this->assertCount(300, BandList::parse('1 to 300'));
  }

  /**
   * The worked example from the workflow spec, and the cases around it.
   */
  public function testShortfall(): void {
    // 60 on record and counts of 58, 56 and 57: 3 > 2 × 2 ÷ √3 = 2.3.
    $this->assertEqualsWithDelta(3.0, CountMath::shortfall([2, 4, 3], 0, 2), 1e-9);
    // A single count of 57: 3 < 4.
    $this->assertNull(CountMath::shortfall([3], 0, 2));
    $this->assertSame(5.0, (float) CountMath::shortfall([5], 0, 2));
    // Birds already known to be missing explain the difference.
    $this->assertNull(CountMath::shortfall([2, 4, 3], 3, 2));
    // More birds than are on record.
    $this->assertSame(-5.0, (float) CountMath::shortfall([-5], 0, 2));
    $this->assertNull(CountMath::shortfall([], 4, 2));
  }

}
