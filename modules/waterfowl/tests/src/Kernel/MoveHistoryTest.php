<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_group\GroupMembershipInterface;
use Drupal\farm_location\AssetLocationInterface;
use Drupal\farm_waterfowl\MoveHistory;
use Drupal\farm_waterfowl\Places;
use Drupal\log\Entity\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that all moves read at once give the same answers as farmOS.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class MoveHistoryTest extends WaterfowlTestBase {

  /**
   * Random moves of birds, pairs and flocks, some at the same second.
   */
  public function testSameAsFarm(): void {
    // The same moves in every run.
    mt_srand(20261230);
    $pick = fn (array $from) => $from[mt_rand(0, count($from) - 1)];
    $pens = array_map($this->createPen(...), ['Pen 1', 'Pen 2', 'Pen 3']);
    $flocks = [
      $this->createFlock('Ducks', ['flock_home' => $pens[0]]),
      $this->createFlock('Geese', ['flock_home' => $pens[1]]),
    ];
    $pairs = [$this->createFlock('Pair 1'), $this->createFlock('Pair 2')];
    $birds = [];
    foreach (range(1, 6) as $number) {
      $birds[] = $bird = Asset::create(['type' => 'animal', 'name' => "Bird $number", 'is_fixed' => $number === 6]);
      $bird->save();
    }
    $start = \Drupal::time()->getRequestTime() - 1000;
    foreach (range(1, 60) as $i) {
      $moves = mt_rand(0, 1);
      // A pair can be put in a flock, but not the other way around.
      $assets = $pick([[$pick($birds)], [$pick($birds), $birds[0]], [$pick($pairs)], $moves ? [$pick($flocks)] : [$pick($pairs)]]);
      $into = in_array($assets[0], $pairs, TRUE) ? $flocks : [...$flocks, ...$pairs];
      Log::create([
        'type' => 'observation',
        'name' => "Move $i",
        'status' => mt_rand(0, 7) ? 'done' : 'pending',
        'timestamp' => $start + mt_rand(0, 25) * 10,
        'asset' => array_values(array_unique($assets, SORT_REGULAR)),
      ] + ($moves
        ? ['is_movement' => TRUE, 'location' => mt_rand(0, 5) ? [$pick($pens)] : []]
        : ['is_group_assignment' => TRUE, 'group' => mt_rand(0, 5) ? [$pick($into)] : []]))->save();
    }

    $history = new MoveHistory(\Drupal::database());
    $membership = \Drupal::service(GroupMembershipInterface::class);
    $location = \Drupal::service(AssetLocationInterface::class);
    $places = \Drupal::service(Places::class);
    $ids = fn (array $assets) => array_map(fn (AssetInterface $asset) => (int) $asset->id(), array_values($assets));
    $sorted = function (array $assets) use ($ids): array {
      $list = $ids($assets);
      sort($list);
      return $list;
    };
    $seen = 0;
    foreach (range($start - 10, $start + 250, 20) as $time) {
      foreach ([...$flocks, ...$pairs, ...$birds] as $asset) {
        $case = $asset->label() . ' at ' . ($time - $start);
        $this->assertSame($ids($membership->getGroup($asset, $time)), $history->groups((int) $asset->id(), $time), $case);
        $expected = $ids($location->getLocation($asset, $time));
        $this->assertSame($expected, $history->locations((int) $asset->id(), $time), $case);
        $seen += count($expected);
        $this->assertSame($sorted($places->sharedWith($asset, $time)), $sorted($places->during(fn () => $places->sharedWith($asset, $time))), $case);
      }
      foreach ($pens as $pen) {
        $this->assertSame($sorted($location->getAssetsByLocation([$pen], $time)), $history->in((int) $pen->id(), $time), $pen->label() . ' at ' . ($time - $start));
        $this->assertSame($sorted($places->at($pen, $time)), $sorted($places->during(fn () => $places->at($pen, $time))));
      }
    }
    // Make sure that this compared something.
    $this->assertGreaterThan(50, $seen);
  }

}
