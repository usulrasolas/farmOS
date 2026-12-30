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
   * The colors in these tests.
   */
  protected const array COLORS = ['Red', 'Blue', 'Light blue', 'Gold'];

  /**
   * Bands are read the way they are typed.
   */
  #[DataProvider('lists')]
  public function testParse(string $text, array $bands): void {
    $this->assertSame($bands, BandList::parse($text, self::COLORS));
  }

  /**
   * What is typed, and the bands in it.
   */
  public static function lists(): array {
    return [
      'commas and lines' => ["17, 18;19\n\n 20 ,", ['17', '18', '19', '20']],
      'colors' => ['red  17, Blue 4', ['Red 17', 'Blue 4']],
      'run' => ['9 to 11', ['9', '10', '11']],
      'run with color' => ['red 9 to 11', ['Red 9', 'Red 10', 'Red 11']],
      'run with color twice' => ['red 9 to Red 10', ['Red 9', 'Red 10']],
      'run with color last' => ['9 to 10 red', ['Red 9', 'Red 10']],
      'longer color' => ['LIGHT  blue 3, lightblue4', ['Light blue 3', 'Light blue 4']],
      'only a color' => ['gold', ['Gold']],
      'dash after color' => ['red-5', ['Red 5']],
      'color inside a word' => ['Fred 5, redwood 6', ['Fred 5', 'redwood 6']],
      'two colors' => ['red blue 5', ['red blue 5']],
      'letters' => ['A7, red A7', ['A7', 'Red A7']],
      'leading zeros' => ['008..010', ['008', '009', '010']],
      'year in front' => ['26-08 to 10', ['26-08', '26-09', '26-10']],
      'dash is no run' => ['26-104', ['26-104']],
      'one bird' => ['5 to 5', ['5']],
      'twice' => ['5, 5', ['5', '5']],
      'nothing' => [" ,\n", []],
    ];
  }

  /**
   * One band has one key, however it is typed, and the color is part of it.
   */
  public function testKey(): void {
    $keys = fn (string ...$bands) => array_values(array_unique(array_map(fn ($band) => BandList::key($band, self::COLORS), $bands)));
    $this->assertSame(['red|5'], $keys('Red 5', 'red 5', '5 red', 'RED5', '5-red', ' red   5 '));
    $this->assertSame(['red|5', 'blue|5', 'light blue|5', '|5', 'red|'], $keys('red 5', 'blue 5', 'light blue 5', '5', 'red'));
  }

  /**
   * The picked color is for bands that are typed without one.
   */
  public function testPicked(): void {
    $this->assertSame(['Red 1', 'Red 2', 'Red 7'], BandList::parse('1 to 2, red 7', self::COLORS, 'Red'));
    $this->expectException(\DomainException::class);
    BandList::parse('1, blue 7', self::COLORS, 'Red');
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
    // More counts don't make the limit smaller: 2.3 > 2.
    $this->assertNull(CountMath::shortfall(array_fill(0, 20, 2), 0, 2));
    // More birds than are on record.
    $this->assertSame(-5.0, (float) CountMath::shortfall([-5], 0, 2));
    $this->assertNull(CountMath::shortfall([], 4, 2));
  }

}
