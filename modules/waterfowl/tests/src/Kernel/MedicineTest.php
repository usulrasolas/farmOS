<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\Holds;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\MedicineRecorder;
use Drupal\log\Entity\Log;
use Drupal\log\Entity\LogInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for medicine and what may not be sold because of it.
 *
 * The products and the numbers of days are made up.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class MedicineTest extends WaterfowlTestBase {

  /**
   * {@inheritdoc}
   */
  protected $quickFormId = 'medicine';

  /**
   * The farm ducks, which share a pen.
   */
  protected AssetInterface $ducks;

  /**
   * The call ducks.
   */
  protected AssetInterface $calls;

  /**
   * A pen for sick birds.
   */
  protected AssetInterface $sick;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->ducks = $this->createFlock('Farm ducks');
    $this->calls = $this->createFlock('Call ducks');
    $this->sick = $this->createFlock('Sick pen');
  }

  /**
   * Get the date some days from today, or before it if negative.
   */
  protected function day(int $days): string {
    return date('Y-m-d', strtotime("$days days", \Drupal::time()->getCurrentTime()));
  }

  /**
   * Get noon some days ago.
   */
  protected function noon(int $days_ago): int {
    return strtotime($this->day(-$days_ago) . ' 12:00');
  }

  /**
   * Record medicine.
   */
  protected function medicine(array $entry): array {
    return \Drupal::service(MedicineRecorder::class)->record($entry + ['id' => \Drupal::service('uuid')->generate()]);
  }

  /**
   * Give medicine, with 10 days for eggs and 5 for birds unless given.
   */
  protected function give(array $values): LogInterface {
    return $this->medicine(['give' => $values + ['product' => 'Product X', 'egg_days' => '10', 'bird_days' => '5', 'source' => 'vet']])[0];
  }

  /**
   * Check that an entry is refused, and return why.
   */
  protected function refused(array $entry): string {
    $before = count(Log::loadMultiple());
    try {
      $this->medicine($entry);
    }
    catch (InvalidRoundException $e) {
      $this->assertCount($before, Log::loadMultiple());
      return $e->getMessage();
    }
    $this->fail('The entry should have been refused.');
  }

  /**
   * Record birds at noon some days ago.
   */
  protected function birds(int $days_ago, array $entry): array {
    return \Drupal::service(BirdRecorder::class)->record($entry + [
      'id' => \Drupal::service('uuid')->generate(),
      'timestamp' => $this->noon($days_ago),
    ]);
  }

  /**
   * Add banded birds some days ago.
   */
  protected function add(string $bands, AssetInterface $flock, int $days_ago = 90, string $sex = 'F'): void {
    $this->birds($days_ago, ['add' => ['bands' => $bands, 'breed' => 'Runner', 'flock' => $flock->id(), 'sex' => $sex]]);
  }

  /**
   * Get a banded bird that is or was on record.
   */
  protected function bird(string $band): AssetInterface {
    $register = \Drupal::service(BirdRegister::class);
    return ($register->banded() + $register->banded(TRUE))["|$band"];
  }

  /**
   * Get the service that works out holds.
   */
  protected function holds(): Holds {
    return \Drupal::service(Holds::class);
  }

  /**
   * Check if eggs that a flock laid on a day are held.
   */
  protected function eggsHeld(AssetInterface $flock, int $day): bool {
    return (bool) $this->holds()->eggs($this->day($day), $this->day($day), $flock);
  }

  /**
   * One treated duck holds the eggs of the whole pen, but only itself.
   */
  public function testOneDuckHoldsThePen(): void {
    $this->add('1 to 3', $this->ducks);
    $log = $this->give(['bands' => '2', 'date' => $this->day(-4), 'last' => $this->day(-2), 'dose' => '1 ml by mouth', 'vet' => 'Dr. A']);
    $this->assertSame('medical', $log->bundle());
    $this->assertSame('Medicine: Product X, Runner 2', $log->label());
    $this->assertSame('Dr. A', $log->get('vet')->value);
    $this->assertSame('Product X', $log->get('quantity')->referencedEntities()[0]->get('material_type')->referencedEntities()[0]->label());

    // This duck is known to be female, so only one day is given.
    $lines = implode(' ', $this->holds()->describe($this->holds()->current()[$log->id()]));
    $this->assertStringContainsString('Don’t sell Runner 2 before ' . date('D, M j', strtotime($this->day(9))) . '.', $lines);

    // Last dose on day -2 plus 10 days is day 8, so day 9 is free.
    $held = array_map(fn (int $day) => $this->eggsHeld($this->ducks, $day), [-5, -4, 0, 8, 9]);
    $this->assertSame([FALSE, TRUE, TRUE, TRUE, FALSE], $held);
    $this->assertFalse($this->eggsHeld($this->calls, 0));
    // Eggs of an unnamed flock may be from this pen.
    $this->assertCount(1, $this->holds()->eggs($this->day(0), $this->day(0)));

    // A hen that is sold still lays held eggs, so the longer wait counts.
    $this->assertCount(1, $this->holds()->bird($this->bird('2'), $this->day(8)));
    $this->assertCount(0, $this->holds()->bird($this->bird('2'), $this->day(9)));
    $this->assertCount(0, $this->holds()->bird($this->bird('1'), $this->day(0)));
  }

  /**
   * A drake holds no eggs, and only the days for birds count for a drake.
   */
  public function testDrake(): void {
    $this->add('7', $this->ducks, 90, 'M');
    $this->give(['bands' => '7', 'once' => '1']);
    $this->assertFalse($this->eggsHeld($this->ducks, 0));
    $this->assertCount(1, $this->holds()->bird($this->bird('7'), $this->day(5)));
    $this->assertCount(0, $this->holds()->bird($this->bird('7'), $this->day(6)));
  }

  /**
   * A bird that is kept apart from the first dose doesn't hold its old pen.
   */
  public function testKeptApart(): void {
    $this->add('1 to 3', $this->ducks);
    $this->give(['bands' => '2', 'apart' => $this->sick->id(), 'date' => $this->day(-4), 'last' => $this->day(-2)]);
    $this->assertFalse($this->eggsHeld($this->ducks, -4));
    $this->assertTrue($this->eggsHeld($this->sick, -4));
    $this->assertSame('Sick pen', \Drupal::service(BirdRegister::class)->flock($this->bird('2'), $this->noon(0))->label());

    // Back too early, it holds the pen from that day on.
    $this->birds(1, ['change' => ['what' => 'moved', 'bands' => '2', 'flock' => $this->ducks->id()]]);
    $held = array_map(fn (int $day) => $this->eggsHeld($this->ducks, $day), [-2, -1, 8, 9]);
    $this->assertSame([FALSE, TRUE, TRUE, FALSE], $held);
  }

  /**
   * Taken out later, it holds its old pen only up to that day.
   */
  public function testMovedOutLater(): void {
    $this->add('1 to 3', $this->ducks);
    $this->give(['bands' => '2', 'date' => $this->day(-6), 'last' => $this->day(-5)]);
    $this->birds(3, ['change' => ['what' => 'moved', 'bands' => '2', 'flock' => $this->sick->id()]]);
    $held = array_map(fn (int $day) => $this->eggsHeld($this->ducks, $day), [-6, -3, -2]);
    $this->assertSame([TRUE, TRUE, FALSE], $held);
    $this->assertTrue($this->eggsHeld($this->sick, -2));
    // A bird that dies ends it the same way.
    $this->birds(1, ['change' => ['what' => 'died', 'bands' => '2']]);
    $this->assertTrue($this->eggsHeld($this->sick, -1));
    $this->assertFalse($this->eggsHeld($this->sick, 0));
    $this->assertTrue($this->eggsHeld($this->ducks, -4));
  }

  /**
   * A goose pair holds its own eggs and unmatched ones, not another pair's.
   */
  public function testGoosePairs(): void {
    $geese = $this->createFlock('Geese');
    $pairs = [$this->createFlock('Pair 1'), $this->createFlock('Pair 2')];
    foreach ($pairs as $pair) {
      $this->assignFlock($pair, $geese);
    }
    $first = $this->give(['who' => "flock:{$pairs[0]->id()}", 'once' => '1']);
    $held = array_map(fn (AssetInterface $flock) => $this->eggsHeld($flock, 1), [$pairs[0], $geese, $pairs[1]]);
    $this->assertSame([TRUE, TRUE, FALSE], $held);
    $this->medicine(['treated' => [$first->id() => ['status' => 'mistake', 'why' => 'Wrong pair']]]);
    $this->assertFalse($this->eggsHeld($geese, 1));

    $this->give(['who' => "flock:{$geese->id()}", 'once' => '1']);
    $this->assertTrue($this->eggsHeld($pairs[1], 1));
  }

  /**
   * The hold follows birds that leave a treated flock.
   */
  public function testLeavingTreatedFlock(): void {
    $this->add('1 to 3', $this->ducks);
    $this->add('9', $this->calls);
    $this->give(['who' => "flock:{$this->ducks->id()}", 'date' => $this->day(-6), 'last' => $this->day(-5)]);
    $this->birds(3, ['change' => ['what' => 'moved', 'bands' => '1', 'flock' => $this->calls->id()]]);
    $this->birds(2, ['change' => ['what' => 'moved', 'bands' => '9', 'flock' => $this->ducks->id()]]);
    $held = array_map(fn (int $day) => $this->eggsHeld($this->calls, $day), [-4, -3, 5, 6]);
    $this->assertSame([FALSE, TRUE, TRUE, FALSE], $held);
    $this->assertCount(1, $this->holds()->bird($this->bird('1'), $this->day(0)));
    // This one came after the last dose.
    $this->assertCount(0, $this->holds()->bird($this->bird('9'), $this->day(0)));
  }

  /**
   * The hold follows treated young when they are split up and banded.
   */
  public function testYoungThatAreBanded(): void {
    \Drupal::service('Drupal\farm_waterfowl\IncubationRecorder')->record([
      'id' => \Drupal::service('uuid')->generate(),
      'brood' => ['breed' => 'Runner', 'hatched' => '6', 'brooder' => '1', 'date' => $this->day(-60)],
    ]);
    $register = \Drupal::service(BirdRegister::class);
    $young = array_key_first($register->young($this->noon(0)));
    $this->give(['who' => "young:$young", 'date' => $this->day(-6), 'last' => $this->day(-5)]);
    $this->birds(4, ['young' => [$young => ['to' => "outside:{$this->ducks->id()}", 'number' => '4']]]);
    $split = array_values(array_diff(array_keys($register->young($this->noon(0))), [$young]))[0];
    $this->assertCount(1, $this->holds()->bird($register->young($this->noon(0))[$split]['young'], $this->day(0)));
    $this->birds(3, ['young' => [$split => ['bands' => '51', 'flock' => $this->calls->id()]]]);
    $this->assertCount(1, $this->holds()->bird($this->bird('51'), $this->day(5)));
    $this->assertCount(0, $this->holds()->bird($this->bird('51'), $this->day(6)));
    $this->assertTrue($this->eggsHeld($this->calls, 0));
  }

  /**
   * A hold stays open until the last dose and the days are known.
   */
  public function testOpenUntilKnown(): void {
    $log = $this->medicine(['give' => ['who' => "flock:{$this->calls->id()}", 'product' => 'Product X', 'date' => $this->day(-3)]])[0];
    $this->assertTrue($this->eggsHeld($this->calls, 500));
    $this->medicine(['treated' => [$log->id() => ['last' => $this->day(-1), 'egg_days' => '3', 'source' => 'label']]]);
    $this->assertTrue($this->eggsHeld($this->calls, 2));
    $this->assertFalse($this->eggsHeld($this->calls, 3));
    // The days for birds are still missing.
    $treatment = $this->holds()->current()[$log->id()];
    $this->assertSame($this->day(2), $treatment['eggs_until']);
    $this->assertNull($treatment['birds_until']);
  }

  /**
   * A hold can be made longer, and only with a reason shorter or cleared.
   */
  public function testExtendAndClear(): void {
    $log = $this->give(['who' => "flock:{$this->calls->id()}", 'date' => $this->day(-3), 'last' => $this->day(-3)]);
    $change = fn (array $values) => ['treated' => [$log->id() => $values]];
    $this->medicine($change(['egg_days' => '20']));
    $this->assertTrue($this->eggsHeld($this->calls, 17));
    $this->assertStringContainsString('why', $this->refused($change(['egg_days' => '4'])));
    $this->assertStringContainsString('why', $this->refused($change(['status' => 'clear'])));
    $this->medicine($change(['status' => 'clear', 'why' => 'The vet tested the eggs']));
    // Eggs that were laid before stay held.
    $this->assertTrue($this->eggsHeld($this->calls, -1));
    $this->assertFalse($this->eggsHeld($this->calls, 0));
    $this->assertSame([], $this->holds()->current());

    // Every change is kept as a revision.
    $storage = \Drupal::entityTypeManager()->getStorage('log');
    $log = $storage->load($log->id());
    $this->assertStringContainsString('The vet tested the eggs', $log->get('notes')->value);
    $revisions = $storage->getQuery()->accessCheck(FALSE)->allRevisions()->condition('id', $log->id())->execute();
    $this->assertCount(3, $revisions);
  }

  /**
   * Entries that would give a wrong hold are refused.
   */
  public function testRefused(): void {
    $this->add('1 to 3', $this->ducks);
    $flock = ['who' => "flock:{$this->ducks->id()}", 'product' => 'Product X'];
    $this->assertStringContainsString('label or your vet', $this->refused(['give' => $flock + ['egg_days' => '3']]));
    $this->assertStringContainsString('before the first', $this->refused(['give' => $flock + ['last' => $this->day(-1)]]));
    $this->assertStringContainsString('future', $this->refused(['give' => $flock + ['date' => $this->day(1)]]));
    $this->assertStringContainsString('which medicine', $this->refused(['give' => ['who' => $flock['who']]]));
    $this->assertStringContainsString('who got', $this->refused(['give' => ['product' => 'Product X']]));
    $this->assertStringContainsString('not both', $this->refused(['give' => $flock + ['bands' => '1']]));
    $this->assertStringContainsString('Not on record', $this->refused(['give' => ['bands' => '99', 'product' => 'Product X']]));
    $this->assertStringContainsString('whole flock', $this->refused(['give' => $flock + ['apart' => $this->sick->id()]]));
    $this->assertStringContainsString('whole number', $this->refused(['give' => $flock + ['egg_days' => '-3', 'source' => 'vet']]));
    $this->assertStringContainsString('no longer', $this->refused(['treated' => [999 => ['egg_days' => '3']]]));
    $this->assertStringContainsString('Nothing', $this->refused([]));
  }

  /**
   * A planned last dose may be in the future.
   */
  public function testPlannedEnd(): void {
    $this->give(['who' => "flock:{$this->ducks->id()}", 'last' => $this->day(4)]);
    $this->assertTrue($this->eggsHeld($this->ducks, 14));
    $this->assertFalse($this->eggsHeld($this->ducks, 15));
  }

  /**
   * Medicine in the feed covers every flock of the feeding group.
   */
  public function testFeedingGroup(): void {
    $geese = $this->createFlock('Geese');
    $this->config('farm_waterfowl.settings')->set('feed_groups', [['flocks' => [(int) $this->ducks->id(), (int) $geese->id()], 'unit' => 'lb']])->save();
    $key = array_key_first(\Drupal::service('Drupal\farm_waterfowl\FeedGroups')->load());
    $this->give(['who' => "feed:$key", 'once' => '1']);
    $this->assertTrue($this->eggsHeld($this->ducks, 1) && $this->eggsHeld($geese, 1));
    $this->assertFalse($this->eggsHeld($this->calls, 1));
  }

  /**
   * A resend saves nothing new.
   */
  public function testResend(): void {
    $entry = ['id' => self::ROUND_ID, 'give' => ['who' => "flock:{$this->ducks->id()}", 'product' => 'Product X']];
    $this->assertCount(1, $this->medicine($entry));
    $this->assertCount(0, $this->medicine($entry));
    $this->assertCount(1, $this->holds()->current());
  }

  /**
   * Only those who may delete any medical log can delete a treatment.
   */
  public function testDelete(): void {
    // The first user in a test may do anything.
    $this->createUser();
    $worker = $this->createUser(['view any medical log', 'update any medical log', 'delete own medical log']);
    $manager = $this->createUser(['view any medical log', 'delete any medical log']);
    $treatment = ['type' => 'medical', 'name' => 'Treatment', 'uid' => $worker->id(), 'status' => 'done'];
    $medicine = Log::create($treatment + ['quick' => [Holds::FORM]]);
    $medicine->save();
    $other = Log::create($treatment);
    $other->save();
    $this->assertFalse($medicine->access('delete', $worker));
    $this->assertTrue($medicine->access('update', $worker));
    $this->assertTrue($medicine->access('delete', $manager));
    $this->assertTrue($other->access('delete', $worker));
  }

  /**
   * What decides a hold is changed on our forms, or by a manager.
   */
  public function testOrdinaryPages(): void {
    // The first user in a test may do anything.
    $this->createUser();
    $types = ['medical', 'waterfowl_sale'];
    // Both see sales, so that the rest of this is about what they may change.
    $permissions = fn (string $delete) => ['see waterfowl money', ...array_merge(...array_map(fn ($type) => ["create $type log", "view any $type log", "update any $type log", "delete $delete $type log"], $types))];
    $worker = $this->createUser($permissions('own'));
    $manager = $this->createUser($permissions('any'));
    $log = function (string $type, string $status, array $values = []): LogInterface {
      $log = Log::create(['type' => $type, 'name' => 'Log', 'status' => $status] + $values);
      $log->save();
      return $log;
    };
    $may = fn (LogInterface $log, string $field) => array_map(fn ($user) => $log->get($field)->access('edit', $user), [$worker, $manager]);

    $medicine = $log('medical', 'done', ['quick' => [Holds::FORM]]);
    foreach (['status', 'timestamp', 'asset', 'quick', 'hold_egg_days', 'hold_cleared'] as $field) {
      $this->assertSame([FALSE, TRUE], $may($medicine, $field), $field);
    }
    $this->assertSame([TRUE, TRUE], $may($medicine, 'notes'));
    $this->assertSame([TRUE, TRUE], $may($log('medical', 'done'), 'status'));

    // A sale that is done was checked. A promise wasn't, until it is handed
    // over.
    $this->assertSame([FALSE, TRUE], $may($log('waterfowl_sale', 'pending'), 'status'));
    $this->assertSame([FALSE, TRUE], $may($log('waterfowl_sale', 'abandoned'), 'status'));
    $sale = $log('waterfowl_sale', 'done');
    $this->assertSame([TRUE, TRUE], $may($sale, 'status'));

    $handler = \Drupal::entityTypeManager()->getAccessControlHandler('log');
    $this->assertFalse($handler->createAccess('waterfowl_sale', $worker));
    $this->assertFalse($sale->access('create', $worker));
    $this->assertTrue($handler->createAccess('waterfowl_sale', $manager));
    $this->assertTrue($handler->createAccess('medical', $worker));
  }

  /**
   * The form shows the holds, and so does the daily round.
   */
  public function testForms(): void {
    $this->submitQuickForm([
      'round_id' => self::ROUND_ID,
      'give' => ['who' => "flock:{$this->ducks->id()}", 'product' => 'Product X', 'once' => 1, 'egg_days' => '10', 'bird_days' => '5', 'source' => 'vet'],
    ]);
    $this->assertCount(1, $this->holds()->current());
    $free = date('D, M j', strtotime($this->day(11)));
    foreach (['medicine', 'daily_round'] as $id) {
      $form = \Drupal::formBuilder()->getForm(QuickForm::class, $id);
      $html = (string) \Drupal::service('renderer')->renderInIsolation($form);
      $this->assertStringContainsString("Don’t sell eggs from Farm ducks laid before $free", $html);
      $this->assertStringContainsString("Don’t sell birds from Farm ducks before $free, or " . date('D, M j', strtotime($this->day(6))) . ' if they are male', $html);
    }
  }

}
