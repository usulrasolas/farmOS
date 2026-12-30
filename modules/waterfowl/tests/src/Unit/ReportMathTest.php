<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\farm_waterfowl\ReportMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the periods and averages of the reports.
 */
#[Group('farm')]
class ReportMathTest extends UnitTestCase {

  /**
   * Test the example in the README.
   */
  public function testMissingDayIsNotZero(): void {
    $eggs = ['2027-01-04' => 30, '2027-01-06' => 0, '2027-01-07' => 36];
    $this->assertSame(22.0, (float) ReportMath::perDay($eggs));
    $this->assertSame(15.0, (float) ReportMath::perDay($eggs, ['2027-01-04', '2027-01-05', '2027-01-06']));
    $this->assertSame(0.0, (float) ReportMath::perDay($eggs, ['2027-01-06']));
    $this->assertNull(ReportMath::perDay($eggs, ['2027-01-05']));
    $this->assertNull(ReportMath::perDay([]));
  }

  /**
   * Test that the bars cover each day of a period once, up to today.
   */
  #[DataProvider('periods')]
  public function testBars(string $period, string $today, int $bars, int $days, string $first): void {
    $split = ReportMath::bars($period, $today);
    $this->assertCount($bars, $split);
    $all = array_merge(...$split);
    $this->assertCount($days, $all);
    $this->assertSame($all, array_unique($all));
    $this->assertSame($first, $all[0]);
    $this->assertSame($today, end($all));
  }

  /**
   * Provide periods, with year ends, a leap day and clock changes in them.
   */
  public static function periods(): array {
    return [
      ['week', '2027-01-02', 7, 7, '2026-12-27'],
      ['month', '2027-03-15', 30, 30, '2027-02-14'],
      ['quarter', '2027-01-02', 13, 91, '2026-10-04'],
      // From March 1, 2027 to February 29, 2028.
      ['year', '2028-02-29', 12, 366, '2027-03-01'],
      // The last month has one day.
      ['year', '2027-03-01', 12, 335, '2026-04-01'],
      ['year', '2027-01-31', 12, 365, '2026-02-01'],
    ];
  }

  /**
   * Test how numbers are written.
   */
  public function testFormat(): void {
    $this->assertSame('0', ReportMath::format(0));
    $this->assertSame('26.2', ReportMath::format(26.153));
    $this->assertSame('30', ReportMath::format(30.04));
    $this->assertSame('1,200', ReportMath::format(1200));
  }

}
