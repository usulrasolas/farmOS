<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\farm_waterfowl\FlockList;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for the list of flocks on the daily round.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class FlockListTest extends WaterfowlTestBase {

  /**
   * Summarize the list as flock name => names of the flocks inside it.
   */
  protected function flockList(): array {
    $summary = [];
    foreach (\Drupal::service(FlockList::class)->load() as $item) {
      $summary[$item['flock']->label()] = array_map(fn ($flock) => $flock->label(), $item['members']);
    }
    return $summary;
  }

  /**
   * Goose pairs are listed under the geese, and old flocks are left out.
   */
  public function testPairsAreListedUnderTheirFlock(): void {
    $trio = $this->createFlock('Trio 2');
    $geese = $this->createFlock('Geese');
    $pair = $this->createFlock('Pair 1');
    $this->createFlock('Farm ducks');
    $this->createFlock('Call ducks');
    $this->createFlock('Last year', ['archived' => TRUE]);
    $this->createPen('Pen');
    $this->assignFlock($pair, $geese);
    $this->assignFlock($trio, $geese);

    $this->assertSame([
      'Call ducks' => [],
      'Farm ducks' => [],
      'Geese' => ['Pair 1', 'Trio 2'],
    ], $this->flockList());
  }

  /**
   * No flock disappears, however the groups are nested.
   */
  public function testEveryFlockIsListedOnce(): void {
    $a = $this->createFlock('A');
    $b = $this->createFlock('B');
    $c = $this->createFlock('C');
    $old = $this->createFlock('Old', ['archived' => TRUE]);
    $orphan = $this->createFlock('Orphan');
    $x = $this->createFlock('X');
    $y = $this->createFlock('Y');
    // A contains B, which contains C.
    $this->assignFlock($b, $a);
    $this->assignFlock($c, $b);
    // The flock this one was in is archived.
    $this->assignFlock($orphan, $old);
    // X and Y contain each other.
    $this->assignFlock($x, $y);
    $this->assignFlock($y, $x);

    $this->assertSame([
      'A' => ['B', 'C'],
      'Orphan' => [],
      'X' => ['Y'],
    ], $this->flockList());
  }

  /**
   * Flocks that the user may not see are left out.
   */
  public function testAccess(): void {
    $this->createFlock('Farm ducks');
    $this->setUpCurrentUser([], ['create harvest log']);
    $this->assertSame([], $this->flockList());
  }

}
