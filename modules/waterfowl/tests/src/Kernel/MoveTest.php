<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\EggBatches;
use Drupal\farm_waterfowl\Holds;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\MedicineRecorder;
use Drupal\farm_waterfowl\MoveRecorder;
use Drupal\farm_waterfowl\Places;
use Drupal\log\Entity\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for moving flocks and birds, and for what depends on where they are.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class MoveTest extends WaterfowlTestBase {

  /**
   * {@inheritdoc}
   */
  protected $quickFormId = 'move';

  /**
   * The farm ducks.
   */
  protected AssetInterface $ducks;

  /**
   * The call ducks.
   */
  protected AssetInterface $calls;

  /**
   * The pen that is the home of the call ducks.
   */
  protected AssetInterface $pen;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->ducks = $this->createFlock('Farm ducks');
    $this->calls = $this->createFlock('Call ducks');
    $this->pen = $this->createPen('Call duck pen');
    $this->save(BirdRecorder::class, 90, ['add' => ['bands' => '1 to 3', 'breed' => 'Runner', 'flock' => $this->ducks->id(), 'sex' => 'F']]);
    $this->save(BirdRecorder::class, 90, ['add' => ['bands' => '11, 12', 'breed' => 'Call duck', 'flock' => $this->calls->id(), 'sex' => 'F']]);
  }

  /**
   * Get noon some days ago.
   */
  protected function noon(int $days_ago): int {
    return strtotime(date('Y-m-d', strtotime("-$days_ago days", \Drupal::time()->getCurrentTime())) . ' 12:00');
  }

  /**
   * Get the day some days ago.
   */
  protected function day(int $days_ago): string {
    return date('Y-m-d', $this->noon($days_ago));
  }

  /**
   * Save an entry at noon some days ago.
   */
  protected function save(string $recorder, int $days_ago, array $entry): array {
    return \Drupal::service($recorder)->record($entry + [
      'id' => \Drupal::service('uuid')->generate(),
      'timestamp' => $this->noon($days_ago),
    ]);
  }

  /**
   * Move something at noon some days ago, and get the names of the logs.
   */
  protected function move(int $days_ago, array $move): array {
    return array_map(fn ($log) => $log->label(), $this->save(MoveRecorder::class, $days_ago, ['move' => $move]));
  }

  /**
   * Check that a move is refused, and return why.
   */
  protected function refused(int $days_ago, array $move): string {
    $before = [count(Log::loadMultiple()), count(Asset::loadMultiple())];
    try {
      $this->move($days_ago, $move);
    }
    catch (InvalidRoundException $e) {
      $this->assertSame($before, [count(Log::loadMultiple()), count(Asset::loadMultiple())]);
      return $e->getMessage();
    }
    $this->fail('The move should have been refused.');
  }

  /**
   * Get a bird by its number.
   */
  protected function bird(string $band): AssetInterface {
    $register = \Drupal::service(BirdRegister::class);
    return ($register->banded() + $register->banded(TRUE))["|$band"];
  }

  /**
   * Get the names of the places of an asset, also as farmOS itself sees it.
   */
  protected function where(AssetInterface $asset, int $days_ago = 0): string {
    $time = $days_ago ? $this->noon($days_ago) : \Drupal::time()->getCurrentTime();
    $names = fn (array $places) => implode(', ', array_map(fn ($place) => $place->label(), $places));
    $where = $names(\Drupal::service(Places::class)->of($asset, $time));
    $this->assertSame($names(\Drupal::service('asset.location')->getLocation($asset, $time)), $where);
    return $where;
  }

  /**
   * Get the name of the flock of an asset.
   */
  protected function flockOf(AssetInterface $asset, int $days_ago = 0): ?string {
    return \Drupal::service(BirdRegister::class)->flock($asset, $days_ago ? $this->noon($days_ago) : \Drupal::time()->getCurrentTime())?->label();
  }

  /**
   * Count the birds of a flock.
   */
  protected function total(AssetInterface $flock, int $days_ago = 0): int {
    $now = \Drupal::time()->getCurrentTime();
    return array_sum(\Drupal::service(BirdRegister::class)->total($flock, $days_ago ? $this->noon($days_ago) : $now, $now));
  }

  /**
   * Check if eggs that a flock laid some days ago are held.
   */
  protected function eggsHeld(AssetInterface $flock, int $days_ago): bool {
    return (bool) \Drupal::service(Holds::class)->eggs($this->day($days_ago), $this->day($days_ago), $flock);
  }

  /**
   * Give medicine for one day, with 10 days to wait for eggs.
   */
  protected function give(int $days_ago, array $values): void {
    $this->save(MedicineRecorder::class, $days_ago, [
      'give' => $values + ['product' => 'Product X', 'once' => '1', 'egg_days' => '10', 'bird_days' => '5', 'source' => 'vet'],
    ]);
  }

  /**
   * A flock moves with its birds, to a new place that becomes its home.
   */
  public function testFlock(): void {
    $flock = ['who' => "flock:{$this->ducks->id()}"];
    $this->assertSame(['Moved to Night pen, their home: Farm ducks'], $this->move(20, $flock + ['new_place' => ' Night  pen ', 'home' => '1']));
    $this->assertSame('Night pen', $this->where($this->bird('1')));
    $flock_now = Asset::load($this->ducks->id());
    $this->assertInstanceOf(AssetInterface::class, $flock_now);
    $home = \Drupal::service(Places::class)->home($flock_now);
    $this->assertInstanceOf(AssetInterface::class, $home);
    $this->assertSame('Night pen', $home->label());
    $this->assertTrue((bool) $home->get('is_location')->value);

    // Moving away and back changes neither the home nor who is in the flock.
    $pasture = $this->createPen('Pasture');
    $this->move(10, $flock + ['place' => $pasture->id()]);
    $this->assertSame('Pasture', $this->where($this->bird('1')));
    $this->assertSame('Night pen', $this->where($this->bird('1'), 11));
    $this->move(5, $flock + ['place' => $home->id()]);
    $this->assertSame('Night pen', $this->where($this->ducks));
    $this->assertSame([3, 3], [$this->total($this->ducks), $this->total($this->ducks, 10)]);

    $this->assertStringContainsString('There is already a place called Night pen', $this->refused(1, $flock + ['new_place' => 'night pen']));
    $this->assertStringContainsString('Choose the place', $this->refused(1, $flock));
    $this->assertStringContainsString('before Farm ducks was put', $this->refused(1, $flock + ['place' => $pasture->id(), 'date' => $this->day(7)]));
    $this->assertStringContainsString('but not both', $this->refused(1, $flock + ['bands' => '1', 'place' => $pasture->id()]));
    $this->assertStringContainsString('Choose who moved', $this->refused(1, ['place' => $pasture->id()]));
    $this->assertStringContainsString('no longer on record', $this->refused(1, $flock + ['place' => $this->calls->id()]));
  }

  /**
   * Going to the home of another flock asks whether the bird joins it.
   */
  public function testHome(): void {
    $this->move(20, ['who' => "flock:{$this->calls->id()}", 'place' => $this->pen->id(), 'home' => '1']);
    $this->assertSame('Call duck pen belongs to Call ducks. Say whether Runner 1 joins that flock or not.', $this->refused(10, ['bands' => '1', 'place' => $this->pen->id()]));

    // Yes does both in one log.
    $this->assertSame(['Moved to Call duck pen, into Call ducks: Runner 1'], $this->move(10, ['bands' => '1', 'place' => $this->pen->id(), 'join' => "flock:{$this->calls->id()}"]));
    $this->assertSame(['Call duck pen', 'Call ducks'], [$this->where($this->bird('1')), $this->flockOf($this->bird('1'))]);
    $this->assertSame([2, 3], [$this->total($this->ducks), $this->total($this->calls)]);
    $this->assertSame([3, 2], [$this->total($this->ducks, 11), $this->total($this->calls, 11)]);

    // No changes only the place.
    $this->move(9, ['bands' => '2', 'place' => $this->pen->id(), 'join' => 'stay']);
    $this->assertSame(['Call duck pen', 'Farm ducks'], [$this->where($this->bird('2')), $this->flockOf($this->bird('2'))]);
    $this->assertSame([2, 3], [$this->total($this->ducks), $this->total($this->calls)]);

    // A bird that comes home isn't asked, and the home counts while the flock
    // is away.
    $pond = $this->createPen('Pond');
    $this->move(8, ['bands' => '11', 'place' => $pond->id()]);
    $this->move(7, ['bands' => '11', 'place' => $this->pen->id()]);
    $this->assertSame('Call ducks', $this->flockOf($this->bird('11')));
    $this->move(6, ['who' => "flock:{$this->calls->id()}", 'place' => $pond->id()]);
    $this->assertStringContainsString('belongs to Call ducks', $this->refused(5, ['bands' => '3', 'place' => $this->pen->id()]));

    // A whole flock is asked too. It then is part of the other, and can leave.
    $ducks = ['who' => "flock:{$this->ducks->id()}", 'place' => $this->pen->id()];
    $this->assertStringContainsString('whether Farm ducks joins', $this->refused(4, $ducks));
    $this->move(4, $ducks + ['join' => "flock:{$this->calls->id()}"]);
    $this->assertSame('Call ducks', $this->flockOf($this->ducks));
    $this->assertStringContainsString('can’t join itself', $this->refused(3, ['who' => "flock:{$this->calls->id()}", 'join' => "flock:{$this->ducks->id()}"]));
    $this->move(3, ['who' => "flock:{$this->ducks->id()}", 'join' => 'own']);
    $this->assertNull($this->flockOf($this->ducks));
    $this->assertSame('Farm ducks', $this->flockOf($this->bird('3')));
  }

  /**
   * A bird that changes flocks goes along, and a lost one can come back.
   */
  public function testFlockOnly(): void {
    $this->move(20, ['who' => "flock:{$this->calls->id()}", 'place' => $this->pen->id()]);
    $sick = $this->createPen('Sick pen');
    $this->move(19, ['bands' => '1', 'place' => $sick->id()]);
    $this->assertSame(['Moved to Call ducks: Runner 1'], $this->move(18, ['bands' => '1', 'join' => "flock:{$this->calls->id()}"]));
    $this->assertSame('Call duck pen', $this->where($this->bird('1')));

    $this->move(17, ['bands' => '2', 'place' => $sick->id()]);
    $this->save(BirdRecorder::class, 16, ['change' => ['bands' => '2', 'what' => 'missing']]);
    $this->assertSame('', $this->where($this->bird('2')));
    $this->assertStringContainsString('isn’t in a flock now', $this->refused(15, ['bands' => '2', 'place' => $sick->id()]));
    $this->move(15, ['bands' => '2', 'place' => $sick->id(), 'join' => "flock:{$this->ducks->id()}"]);
    $this->assertSame(['Sick pen', 'Farm ducks'], [$this->where($this->bird('2')), $this->flockOf($this->bird('2'))]);
    $this->assertFalse((bool) $this->bird('2')->get('archived')->value);
    $this->assertStringContainsString('Not on record: 99', $this->refused(1, ['bands' => '99', 'place' => $sick->id()]));
  }

  /**
   * Birds that are kept somewhere else stay there when their flock moves.
   */
  public function testApart(): void {
    [$yard, $sick, $pasture, $nest] = array_map($this->createPen(...), ['Yard', 'Sick pen', 'Pasture', 'Nest']);
    $pairs = array_map($this->createFlock(...), ['Pair 1', 'Pair 2']);
    foreach ($pairs as $pair) {
      $this->save(MoveRecorder::class, 30, ['move' => ['who' => "flock:{$pair->id()}", 'join' => "flock:{$this->ducks->id()}"]]);
    }
    $this->save(BirdRecorder::class, 29, ['add' => ['bands' => '21', 'breed' => 'Toulouse goose', 'flock' => $pairs[0]->id()]]);
    $ducks = ['who' => "flock:{$this->ducks->id()}"];
    $this->move(20, $ducks + ['place' => $yard->id()]);
    // A bird in a flock inside the one that moved goes along.
    $this->assertSame('Yard', $this->where($this->bird('21')));
    $this->move(19, ['bands' => '1', 'place' => $sick->id()]);
    $this->move(19, ['who' => "flock:{$pairs[1]->id()}", 'place' => $nest->id()]);

    $this->assertSame([
      'Moved to Pasture: Farm ducks',
      'Stayed in Sick pen: Runner 1',
      'Stayed in Nest: Pair 2',
    ], $this->move(10, $ducks + ['place' => $pasture->id()]));
    $this->assertSame(['Sick pen', 'Pasture', 'Pasture', 'Nest'], array_map($this->where(...), [$this->bird('1'), $this->bird('2'), $this->bird('21'), $pairs[1]]));

    $this->assertSame(['Moved to Yard: Farm ducks'], $this->move(5, $ducks + ['place' => $yard->id(), 'bring' => '1']));
    $this->assertSame(['Yard', 'Yard'], array_map($this->where(...), [$this->bird('1'), $pairs[1]]));

    // A flock can't move on a day before a bird was brought back to it.
    $this->move(4, ['bands' => '1', 'place' => $sick->id()]);
    $this->move(3, ['bands' => '1', 'place' => $yard->id()]);
    $this->assertStringContainsString('before Runner 1 was put', $this->refused(1, $ducks + ['place' => $pasture->id(), 'date' => $this->day(4)]));
  }

  /**
   * Eggs are on hold wherever a treated bird can have laid them.
   */
  public function testHolds(): void {
    $this->move(40, ['who' => "flock:{$this->calls->id()}", 'place' => $this->pen->id(), 'home' => '1']);
    $sick = $this->createPen('Sick pen');
    $this->give(20, ['bands' => '1']);
    $this->assertSame([TRUE, FALSE], [$this->eggsHeld($this->ducks, 18), $this->eggsHeld($this->calls, 18)]);

    // In a pen of its own, the bird still counts for its flock.
    $this->move(18, ['bands' => '1', 'place' => $sick->id()]);
    $this->assertSame([TRUE, FALSE], [$this->eggsHeld($this->ducks, 17), $this->eggsHeld($this->calls, 17)]);

    // With the call ducks, without joining them, it can have laid any egg in
    // their pen. The days it came and left count, and no others.
    $this->move(16, ['bands' => '1', 'place' => $this->pen->id(), 'join' => 'stay']);
    $this->move(14, ['bands' => '1', 'place' => $sick->id()]);
    $held = fn (AssetInterface $flock) => array_map(fn (int $day) => $this->eggsHeld($flock, $day), [17, 16, 15, 14, 13]);
    $this->assertSame([FALSE, TRUE, TRUE, TRUE, FALSE], $held($this->calls));
    $this->assertSame([TRUE, TRUE, TRUE, TRUE, TRUE], $held($this->ducks));

    // The same goes when the call ducks come to where it is.
    $this->move(12, ['who' => "flock:{$this->calls->id()}", 'place' => $sick->id(), 'join' => 'stay']);
    $this->assertSame([FALSE, TRUE, TRUE], array_map(fn (int $day) => $this->eggsHeld($this->calls, $day), [13, 12, 11]));
    // It ends 10 days after the last dose.
    $this->assertSame([TRUE, FALSE], [$this->eggsHeld($this->calls, 10), $this->eggsHeld($this->calls, 9)]);

    // A bird that joins is in the flock, and the hold follows it.
    $this->give(8, ['bands' => '2']);
    $this->move(7, ['bands' => '2', 'place' => $sick->id(), 'join' => "flock:{$this->calls->id()}"]);
    $this->assertSame([TRUE, TRUE, FALSE], [$this->eggsHeld($this->calls, 6), $this->eggsHeld($this->ducks, 7), $this->eggsHeld($this->ducks, 6)]);
  }

  /**
   * A guest that has left again holds eggs only for the days it was there.
   */
  public function testHoldWords(): void {
    $this->move(40, ['who' => "flock:{$this->calls->id()}", 'place' => $this->pen->id(), 'home' => '1']);
    $yard = $this->createPen('Yard');
    $this->move(40, ['who' => "flock:{$this->ducks->id()}", 'place' => $yard->id(), 'home' => '1']);
    $this->give(3, ['bands' => '1']);
    $describe = function (): string {
      $holds = \Drupal::service(Holds::class);
      return implode("\n", array_merge(...array_map($holds->describe(...), array_values($holds->current()))));
    };
    $day = fn (int $days_ago): string => date('D, M j', $this->noon($days_ago));
    // The last day is 10 days after the dose, so day 11 is free.
    $ducks = "Don’t sell eggs from Farm ducks laid before {$day(-8)}.";

    $this->move(2, ['bands' => '1', 'place' => $this->pen->id(), 'join' => 'stay']);
    $this->assertStringContainsString($ducks, $describe());
    $this->assertStringContainsString("Don’t sell eggs from Call ducks laid {$day(2)} to {$day(-7)}.", $describe());

    // It goes home today, and nothing is held after that.
    $now = \Drupal::time()->getCurrentTime();
    $home = fn (int $time, array $move): array => \Drupal::service(MoveRecorder::class)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'timestamp' => $time,
      'move' => $move,
    ]);
    $home($now - 2, ['bands' => '1', 'place' => $yard->id()]);
    $this->assertStringContainsString($ducks, $describe());
    $this->assertStringContainsString("Don’t sell eggs from Call ducks laid {$day(2)} to {$day(0)}.", $describe());

    // A visit within one day names only that day.
    $geese = $this->createFlock('Geese');
    $nest = $this->createPen('Nest');
    $home($now - 2, ['who' => "flock:{$geese->id()}", 'place' => $nest->id()]);
    $home($now - 1, ['bands' => '1', 'place' => $nest->id(), 'join' => 'stay']);
    $home($now, ['bands' => '1', 'place' => $yard->id()]);
    $this->assertStringContainsString("Don’t sell eggs from Geese laid on {$day(0)}.", $describe());
  }

  /**
   * Birds that share a place that is home to both flocks are not guests.
   */
  public function testSharedHome(): void {
    foreach ([$this->calls, $this->ducks] as $flock) {
      $this->move(40, ['who' => "flock:{$flock->id()}", 'place' => $this->pen->id(), 'home' => '1', 'join' => 'stay']);
    }
    $this->give(20, ['who' => "flock:{$this->ducks->id()}"]);
    $this->assertSame([TRUE, FALSE], [$this->eggsHeld($this->ducks, 18), $this->eggsHeld($this->calls, 18)]);
  }

  /**
   * Young are split when some move, and going outside asks about banding.
   */
  public function testYoung(): void {
    $this->move(40, ['who' => "flock:{$this->calls->id()}", 'place' => $this->pen->id(), 'home' => '1']);
    $log = $this->save(IncubationRecorder::class, 21, ['brood' => ['breed' => 'Call duck', 'hatched' => '10', 'brooder' => '1']])[0];
    $young = $log->get('asset')->referencedEntities()[0];
    $register = \Drupal::service(BirdRegister::class);
    $now = \Drupal::time()->getCurrentTime();
    $who = ['who' => "young:{$young->id()}"];

    $this->assertStringContainsString('inside or outside', $this->refused(15, $who + ['new_place' => 'Brooder room']));
    $this->move(15, $who + ['new_place' => 'Brooder room', 'stage' => 'brooder']);
    $data = $register->read($young, $now);
    $this->assertSame(['brooder', 10], [$data['stage'], $data['number']]);
    $this->assertGreaterThan(30, EggBatches::days($now, $data['due']));
    $this->assertSame('Brooder room', $this->where($young));

    $out = $who + ['place' => $this->pen->id(), 'stage' => 'outside', 'number' => '4'];
    $this->assertStringContainsString('joins that flock or not', $this->refused(5, $out));
    $this->assertStringContainsString('has 10 birds left', $this->refused(5, ['number' => '11', 'join' => 'stay'] + $out));
    $name = $this->move(5, $out + ['join' => "flock:{$this->calls->id()}"])[0];
    $this->assertStringStartsWith('Moved 4 to Call duck pen with Call ducks: ', $name);
    $groups = $register->young($now);
    $this->assertCount(2, $groups);
    $moved = reset($groups);
    $this->assertSame([4, 'outside', 'Call ducks'], [$moved['number'], $moved['stage'], $moved['flock']->label()]);
    $this->assertTrue(BirdRegister::isDue($moved, $now));
    $this->assertSame('Call duck pen', $this->where($moved['young']));
    $this->assertSame(6, $register->read($young, $now)['number']);
    $this->assertSame('Brooder room', $this->where($young));
    $this->assertSame([6, 2], [$this->total($this->calls), $this->total($this->calls, 6)]);

    // Going out with the flock on the Birds form moves them as well.
    $this->save(BirdRecorder::class, 2, ['young' => [$young->id() => ['to' => "outside:{$this->calls->id()}"]]]);
    $this->assertSame('Call duck pen', $this->where($young));
    // Those that get a band stay where they are.
    $this->save(BirdRecorder::class, 1, ['young' => [$young->id() => ['bands' => '31 to 36']]]);
    $this->assertSame(['Call duck pen', 'Call ducks'], [$this->where($this->bird('31')), $this->flockOf($this->bird('31'))]);
  }

  /**
   * Places that were added elsewhere in farmOS can be used, whatever the types.
   */
  public function testPlaces(): void {
    $types = \Drupal::entityTypeManager()->getStorage('structure_type');
    $types->create(['id' => 'coop', 'label' => 'Coop'])->save();
    $coop = Asset::create(['type' => 'structure', 'structure_type' => 'coop', 'name' => 'Goose coop']);
    $coop->save();
    $old = Asset::create(['type' => 'structure', 'structure_type' => 'coop', 'name' => 'Old coop', 'archived' => TRUE]);
    $old->save();
    $this->assertSame(['Call duck pen', 'Goose coop'], array_values(array_map(
      fn (AssetInterface $place) => $place->label(),
      \Drupal::service(Places::class)->load(),
    )));
    $flock = ['who' => "flock:{$this->ducks->id()}"];
    $this->move(20, $flock + ['place' => $coop->id(), 'home' => '1']);
    $this->assertSame('Goose coop', $this->where($this->bird('1')));

    // New places are of the type "other", unless that was removed.
    $types->load('other')->delete();
    $this->move(10, $flock + ['new_place' => 'Pond']);
    $this->assertSame('Pond', $this->where($this->ducks));
    $types->load('coop')->delete();
    $this->assertStringContainsString('needs a structure type', $this->refused(5, $flock + ['new_place' => 'Field']));
  }

  /**
   * The update works if structures are in use already, and can run again.
   */
  public function testUpdate(): void {
    $manager = \Drupal::entityDefinitionUpdateManager();
    $manager->uninstallFieldStorageDefinition($manager->getFieldStorageDefinition(Places::HOME, 'asset'));
    $coop = Asset::create(['type' => 'structure', 'structure_type' => 'other', 'name' => 'Goose coop']);
    $coop->save();
    require_once dirname(__DIR__, 3) . '/farm_waterfowl.post_update.php';
    farm_waterfowl_post_update_flock_homes();
    farm_waterfowl_post_update_flock_homes();
    $this->assertSame('Goose coop', Asset::load($coop->id())?->label());
    $this->move(10, ['who' => "flock:{$this->ducks->id()}", 'place' => $coop->id(), 'home' => '1']);
    $this->assertEquals([$this->ducks->id()], array_keys(\Drupal::service(Places::class)->residents($coop)));
  }

  /**
   * Adults without bands are a number, which stays the same in all.
   */
  public function testUnbanded(): void {
    $register = \Drupal::service(BirdRegister::class);
    $now = \Drupal::time()->getCurrentTime();
    $this->move(40, ['who' => "flock:{$this->calls->id()}", 'place' => $this->pen->id(), 'home' => '1']);
    [$yard, $pond] = array_map($this->createPen(...), ['Yard', 'Pond']);
    $this->move(40, ['who' => "flock:{$this->ducks->id()}", 'place' => $yard->id(), 'home' => '1']);
    $this->save(BirdRecorder::class, 30, ['count' => [$this->ducks->id() => '53']]);
    $birds = $register->flockCounts($now)[$this->ducks->id()]['young'];
    $who = ['who' => "young:{$birds->id()}"];
    $calls = ['place' => $this->pen->id(), 'join' => "flock:{$this->calls->id()}"];
    $totals = fn (): array => [$this->total($this->ducks), $this->total($this->calls)];
    $numbers = function () use ($register, $now): array {
      $numbers = [];
      foreach ($register->young($now) as $data) {
        $numbers[(string) $data['young']->label()] = [$data['number'], $data['flock']->label(), $this->where($data['young'])];
      }
      ksort($numbers);
      return $numbers;
    };

    $this->assertStringContainsString('joins that flock or not', $this->refused(20, $who + ['place' => $this->pen->id()]));
    $this->assertStringContainsString('has 50 birds left', $this->refused(20, $who + $calls + ['number' => '51']));
    $this->assertStringContainsString('before Farm ducks without bands was put', $this->refused(20, $who + $calls + ['date' => $this->day(35)]));
    $this->assertStringContainsString('part of Farm ducks already', $this->refused(20, $who + ['join' => "flock:{$this->ducks->id()}"]));

    // 50 = 40 + 10, and the call ducks had no head count yet.
    $this->assertSame(['Moved 10 to Call duck pen, into Call ducks: Farm ducks without bands'], $this->move(20, $who + $calls + ['number' => '10']));
    $this->assertSame([43, 12], $totals());
    $this->assertSame([53, 2], [$this->total($this->ducks, 21), $this->total($this->calls, 21)]);
    // The next ones are added to it.
    $this->move(19, $who + ['number' => '5', 'join' => "flock:{$this->calls->id()}"]);
    $this->assertSame([
      'Call ducks without bands' => [15, 'Call ducks', 'Call duck pen'],
      'Farm ducks without bands' => [35, 'Farm ducks', 'Yard'],
    ], $numbers());

    // Some that are kept elsewhere have their own head count until they are
    // back, and the flock can still be counted.
    $this->move(18, $who + ['number' => '5', 'place' => $pond->id()]);
    $apart = $register->young($now);
    $apart = array_values(array_filter($apart, fn (array $data) => $data['number'] === 5))[0]['young'];
    $this->assertContains([5, 'Farm ducks', 'Pond'], $numbers());
    $this->assertSame([38, 17], $totals());
    $this->save(BirdRecorder::class, 17, ['count' => [$this->ducks->id() => '36']]);
    $this->assertSame(28, $numbers()['Farm ducks without bands'][0]);
    $this->assertStringContainsString('before the number of birds in Farm ducks was entered', $this->refused(16, ['who' => "young:{$apart->id()}", 'place' => $yard->id(), 'date' => $this->day(18)]));
    $this->move(16, ['who' => "young:{$apart->id()}", 'place' => $yard->id()]);
    $this->assertSame([33, 'Farm ducks', 'Yard'], $numbers()['Farm ducks without bands']);
    $this->assertCount(2, $numbers());
    $this->assertSame([36, 36, 17], [$this->total($this->ducks, 17), ...$totals()]);
    $this->assertStringContainsString('none left', $this->refused(15, ['who' => "young:{$apart->id()}", 'place' => $pond->id()]));

    // All of them can be away, and birds that are added later are at home.
    $this->move(15, $who + ['place' => $pond->id()]);
    $this->assertSame([33, 'Farm ducks', 'Pond'], $numbers()['Farm ducks without bands']);
    $this->move(14, $who + $calls);
    $this->assertSame([3, 50], $totals());
    $this->save(BirdRecorder::class, 13, ['unbanded' => ['flock' => $this->ducks->id(), 'number' => '7']]);
    $this->assertSame([7, 'Farm ducks', 'Yard'], $numbers()['Farm ducks without bands']);
  }

  /**
   * A hold goes along with birds without bands, from the day they moved.
   */
  public function testUnbandedHold(): void {
    $now = \Drupal::time()->getCurrentTime();
    $register = \Drupal::service(BirdRegister::class);
    $this->save(BirdRecorder::class, 40, ['count' => [$this->ducks->id() => '13', $this->calls->id() => '8']]);
    $this->give(20, ['who' => "flock:{$this->ducks->id()}"]);
    $birds = $register->flockCounts($now)[$this->ducks->id()]['young'];
    $move = ['who' => "young:{$birds->id()}", 'number' => '4', 'join' => "flock:{$this->calls->id()}"];
    $this->move(15, $move);
    $this->assertSame([9, 12], [$this->total($this->ducks), $this->total($this->calls)]);
    $this->assertSame([FALSE, TRUE, TRUE, FALSE], array_map(fn (int $day) => $this->eggsHeld($this->calls, $day), [16, 15, 10, 9]));
    $this->assertSame([6, 4], array_values(array_map(
      fn (array $data) => $data['number'],
      array_filter($register->young($now), fn (array $data) => $data['flock']->id() === $this->calls->id()),
    )));
    // After the hold they are added to the others.
    $this->move(5, $move);
    $this->assertSame(10, $register->flockCounts($now)[$this->calls->id()]['number']);
    $this->assertFalse($this->eggsHeld($this->calls, 4));
  }

  /**
   * The form shows who is where, and works without JavaScript.
   */
  public function testForm(): void {
    $render = function (): string {
      $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'move');
      return (string) \Drupal::service('renderer')->renderInIsolation($form);
    };
    $this->assertStringContainsString('No place entered yet: Call ducks, Farm ducks', $render());
    $this->submitQuickForm(['move' => ['who' => "flock:{$this->calls->id()}", 'place' => $this->pen->id(), 'home' => 1]]);
    $this->submitQuickForm(['move' => ['bands' => '1', 'place' => $this->pen->id()]]);
    $this->assertCount(1, \Drupal::messenger()->messagesByType('error'));
    \Drupal::messenger()->deleteAll();
    $this->submitQuickForm(['move' => ['bands' => '1', 'place' => $this->pen->id(), 'join' => 'stay']]);
    $this->assertSame([], \Drupal::messenger()->messagesByType('error'));
    $text = preg_replace('/\s+/', ' ', strip_tags($render()));
    $this->assertStringContainsString('Call duck pen: Call ducks (home), kept there: Runner 1', $text);
    $this->assertStringContainsString('Farm ducks', $text);

    // Incubators hold eggs, so birds can't be moved there.
    $this->config('farm_waterfowl.settings')->set('incubators', [(int) $this->pen->id()])->save();
    $this->assertStringContainsString('There are no places yet', $render());
  }

}
