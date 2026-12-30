<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\MedicineRecorder;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\farm_waterfowl\RoundSummary;
use Drupal\farm_waterfowl\SaleRecorder;
use Drupal\farm_waterfowl\Sales;
use Drupal\log\Entity\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for the birds without bands in a flock, which are only a number.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class UnbandedTest extends WaterfowlTestBase {

  /**
   * The farm ducks.
   */
  protected AssetInterface $ducks;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->ducks = $this->createFlock('Farm ducks');
  }

  /**
   * Record an entry, of birds unless another recorder is given.
   */
  protected function save(array $entry, string $recorder = BirdRecorder::class): array {
    return \Drupal::service($recorder)->record(['id' => \Drupal::service('uuid')->generate()] + $entry);
  }

  /**
   * Check that an entry is refused and changes nothing, and return why.
   */
  protected function refused(array $entry, string $recorder = BirdRecorder::class): string {
    $before = [count(Log::loadMultiple()), count(Asset::loadMultiple())];
    try {
      $this->save($entry, $recorder);
    }
    catch (InvalidRoundException $e) {
      $this->assertSame($before, [count(Log::loadMultiple()), count(Asset::loadMultiple())]);
      return $e->getMessage();
    }
    $this->fail('The entry should have been refused.');
  }

  /**
   * Get the banded and unbanded birds of a flock.
   */
  protected function total(?AssetInterface $flock = NULL): array {
    $now = \Drupal::time()->getCurrentTime();
    return array_values(\Drupal::service(BirdRegister::class)->total($flock ?? $this->ducks, $now, $now));
  }

  /**
   * Set the number of birds in the farm ducks.
   */
  protected function setNumber(int $number, int $ago = 0): void {
    $this->save(['timestamp' => \Drupal::time()->getCurrentTime() - $ago, 'count' => [$this->ducks->id() => (string) $number]]);
  }

  /**
   * The birds without bands are what is left of the number of birds.
   */
  public function testFlockNumber(): void {
    $id = $this->ducks->id();
    $this->setNumber(52);
    $this->assertSame([0, 52], $this->total());
    $this->save(['add' => ['bands' => '1 to 10', 'breed' => 'Runner', 'flock' => $id, 'counted' => 'no']]);
    $this->assertSame([10, 52], $this->total());
    // 10 + 40 = 50.
    $this->setNumber(50);
    $this->assertSame([10, 40], $this->total());
    $this->setNumber(10);
    $this->assertSame([10, 0], $this->total());
    $this->assertStringContainsString('10 birds on record', $this->refused(['count' => [$id => '9']]));
    // The record is used again, and not made twice.
    $this->setNumber(12);
    $this->assertSame([10, 2], $this->total());
    $this->assertCount(11, \Drupal::entityTypeManager()->getStorage('asset')->loadByProperties(['type' => 'animal']));
  }

  /**
   * The birds of a pair count for the geese too, in any order of entry.
   */
  public function testFlockInside(): void {
    $geese = $this->createFlock('Geese');
    $pair = $this->createFlock('Pair 1');
    $this->assignFlock($pair, $geese);
    $this->save(['count' => [$geese->id() => '9', $pair->id() => '2']]);
    $this->assertSame([0, 9], $this->total($geese));
    $this->assertSame([0, 2], $this->total($pair));
    $this->save(['count' => [$pair->id() => '3']]);
    $this->assertSame([0, 10], $this->total($geese));
    $this->assertStringContainsString('3 birds on record', $this->refused(['count' => [$geese->id() => '2']]));
    $this->save(['count' => [$geese->id() => '2', $pair->id() => '2']]);
    $this->assertSame([0, 2], $this->total($geese));
  }

  /**
   * Birds without bands are added to the number.
   */
  public function testAdd(): void {
    $add = fn (string $number) => ['unbanded' => ['flock' => $this->ducks->id(), 'number' => $number]];
    [$log] = $this->save($add('8'));
    $this->assertSame('Added 8 without bands: Farm ducks', $log->label());
    $this->save($add('4'));
    $this->assertSame([0, 12], $this->total());
    $this->assertStringContainsString('how many', $this->refused($add('0')));
    $this->assertStringContainsString('Choose the flock', $this->refused(['unbanded' => ['number' => '2']]));
    // Nobody is asked to band adults.
    $data = \Drupal::service(BirdRegister::class)->flockCounts(\Drupal::time()->getCurrentTime())[$this->ducks->id()];
    $this->assertNull($data['due']);
  }

  /**
   * Banding birds that were counted keeps the number of birds the same.
   */
  public function testBandCounted(): void {
    $this->setNumber(52);
    $add = fn (string $bands, ?string $counted) => [
      'add' => ['bands' => $bands, 'color' => 'Red', 'breed' => 'Runner', 'flock' => $this->ducks->id(), 'counted' => $counted],
    ];
    $this->assertStringContainsString('52 birds without bands', $this->refused($add('1 to 3', NULL)));
    $this->save($add('1 to 3', 'yes'));
    $this->assertSame([3, 49], $this->total());
    $this->save($add('4', 'no'));
    $this->assertSame([4, 49], $this->total());
    $this->assertStringContainsString('49', $this->refused($add('101 to 150', 'yes')));
    $this->save($add('101 to 149', 'yes'));
    $this->assertSame([53, 0], $this->total());
    // With nothing left to be counted in, there is nothing to ask.
    $this->save($add('200', NULL));
    $this->assertSame([54, 0], $this->total());
  }

  /**
   * Birds that died are taken off the number, and the flock keeps its record.
   */
  public function testDied(): void {
    $this->setNumber(3);
    $id = \Drupal::service(BirdRegister::class)->flockCounts(\Drupal::time()->getCurrentTime())[$this->ducks->id()]['young']->id();
    $this->save(['young' => [$id => ['died' => '3']]]);
    $this->assertSame([0, 0], $this->total());
    $this->assertFalse((bool) Asset::load($id)->get('archived')->value);
    $this->save(['unbanded' => ['flock' => $this->ducks->id(), 'number' => '2']]);
    $this->assertSame([0, 2], $this->total());
  }

  /**
   * A sale without a band names the flock, and lowers its number.
   */
  public function testSell(): void {
    $sell = fn (array $birds) => ['sale' => ['birds' => $birds]];
    $this->assertStringContainsString('Choose the flock', $this->refused($sell(['number' => '2']), SaleRecorder::class));

    // Without a number on record, the flock is still named.
    [$log] = $this->save($sell(['number' => '2', 'flock' => $this->ducks->id()]), SaleRecorder::class);
    $this->assertSame('Sold 2 adult birds from Farm ducks', $log->label());
    $this->assertSame($this->ducks->id(), $log->get('asset')->target_id);
    [$log] = $this->save($sell(['number' => '1', 'flock' => 'other']), SaleRecorder::class);
    $this->assertSame('Sold 1 adult bird, not on record', $log->label());

    $this->setNumber(52);
    [$log] = $this->save($sell(['number' => '2', 'price' => '40', 'flock' => $this->ducks->id()]), SaleRecorder::class);
    $this->assertSame('Sold 2 of Farm ducks without bands, $40.00', $log->label());
    $this->assertSame('birds', $log->get('sale_item')->value);
    $this->assertSame([0, 50], $this->total());
    $this->assertStringContainsString('50', $this->refused($sell(['number' => '51', 'flock' => $this->ducks->id()]), SaleRecorder::class));

    // A bird with a band that isn't on record was counted as one without.
    [$log] = $this->save($sell(['bands' => 'Green 9', 'flock' => $this->ducks->id()]), SaleRecorder::class);
    $this->assertSame('Sold 1 of Farm ducks without bands, band Green 9', $log->label());
    $this->assertSame('Bands not on record: Green 9', $log->get('notes')->value);
    $this->assertSame([0, 49], $this->total());

    // Young that were never entered can name the flock too.
    [$log] = $this->save(['sale' => ['young' => ['who' => "flock:{$this->ducks->id()}", 'number' => '4']]], SaleRecorder::class);
    $this->assertSame('Sold 4 young from Farm ducks', $log->label());
    $this->assertSame([0, 49], $this->total());
  }

  /**
   * A banded bird is only sold from the flock that it is in.
   */
  public function testSellBandFromFlock(): void {
    $calls = $this->createFlock('Call ducks');
    foreach ([['Red 5', $this->ducks], ['Blue 5', $calls]] as [$band, $flock]) {
      $this->save(['add' => ['bands' => $band, 'breed' => 'Runner', 'flock' => $flock->id()]]);
    }
    $sell = fn (string $band, AssetInterface $flock) => ['sale' => ['birds' => ['bands' => $band, 'flock' => $flock->id()]]];
    $this->assertStringContainsString('Not in Call ducks: Runner Red 5', $this->refused($sell('red 5', $calls), SaleRecorder::class));
    // The flock says which bird has the number.
    [$log] = $this->save($sell('5', $calls), SaleRecorder::class);
    $this->assertSame('Sold: Runner Blue 5', $log->label());
    $this->assertSame([0, 0], $this->total($calls));
    $this->assertSame([1, 0], $this->total());
  }

  /**
   * A promise lowers the number when it is handed over.
   */
  public function testPromise(): void {
    $promise = fn (string $number) => $this->save([
      'sale' => ['birds' => ['number' => $number, 'flock' => $this->ducks->id()]],
      'buyer' => ['name' => 'Sam', 'promise' => date('Y-m-d', \Drupal::time()->getCurrentTime())],
    ], SaleRecorder::class)[0];
    $hand_over = fn ($log) => $this->save(['promised' => [$log->id() => ['status' => 'done']]], SaleRecorder::class)[0];

    // Promised before the number was entered.
    $first = $promise('2');
    $this->assertSame('Promised 2 adult birds from Farm ducks to Sam', $first->label());
    $this->setNumber(5, 60);
    $second = $promise('4');
    $this->assertSame([0, 5], $this->total());
    $gone = array_column(\Drupal::service(Sales::class)->promised(), 'gone');
    $this->assertSame([[], []], $gone);
    $this->assertSame('Sold 2 of Farm ducks without bands to Sam', $hand_over($first)->label());
    $this->assertSame([0, 3], $this->total());
    $this->assertStringContainsString('there are 3', (string) \Drupal::service(Sales::class)->promised()[$second->id()]['gone'][0]);
    $this->save(['unbanded' => ['flock' => $this->ducks->id(), 'number' => '1']]);
    $hand_over($second);
    $this->assertSame([0, 0], $this->total());
  }

  /**
   * A medicine that was given before the birds were counted still holds them.
   */
  public function testHold(): void {
    $yesterday = date('Y-m-d', strtotime('-1 day', \Drupal::time()->getCurrentTime()));
    $this->save([
      'give' => [
        'who' => "flock:{$this->ducks->id()}",
        'product' => 'Test product',
        'once' => '1',
        'date' => $yesterday,
        'eggs' => '10',
        'birds' => '20',
        'source' => 'vet',
      ],
    ], MedicineRecorder::class);
    $sale = ['sale' => ['birds' => ['number' => '1', 'flock' => $this->ducks->id()]]];
    $this->assertStringContainsString('On hold', $this->refused($sale, SaleRecorder::class));
    $this->setNumber(5);
    $this->assertStringContainsString('On hold', $this->refused($sale, SaleRecorder::class));
    // Another flock isn't held.
    $sale['sale']['birds']['flock'] = $this->createFlock('Call ducks')->id();
    $this->assertCount(1, $this->save($sale, SaleRecorder::class));
  }

  /**
   * Counts from before the number was entered don't ask for a band check.
   */
  public function testNoFalseBandCheck(): void {
    $now = \Drupal::time()->getCurrentTime();
    $this->save(['timestamp' => $now - 86400, 'flocks' => [$this->ducks->id() => ['count' => '60']]], RoundRecorder::class);
    $this->setNumber(52);
    $register = \Drupal::service(BirdRegister::class);
    $this->assertNull($register->difference($this->ducks, $now));
    $this->save(['unbanded' => ['flock' => $this->createFlock('Call ducks')->id(), 'number' => '9']]);
    $this->assertNull($register->difference($this->ducks, $now));
  }

  /**
   * Eggs in the morning and feed in the evening are two rounds of one day.
   */
  public function testSavedToday(): void {
    $this->config('farm_waterfowl.settings')
      ->set('feed_groups', [['flocks' => [(int) $this->ducks->id()], 'unit' => 'lb']])
      ->save();
    $midnight = strtotime(date('Y-m-d') . ' 00:00');
    $this->save(['timestamp' => $midnight, 'flocks' => [$this->ducks->id() => ['table' => '14']]], RoundRecorder::class);
    $this->save(['timestamp' => $midnight - 60, 'flocks' => [$this->ducks->id() => ['table' => '99']]], RoundRecorder::class);
    $this->save(['timestamp' => $midnight, 'flocks' => [$this->ducks->id() => ['table' => '6', 'count' => '50']]], RoundRecorder::class);
    $key = array_key_first(\Drupal::service(FeedGroups::class)->load());
    $this->save(['timestamp' => $midnight, 'feed' => [$key => [['amount' => '40.5', 'type' => 'Scratch']]]], RoundRecorder::class);
    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'daily_round');
    $html = (string) \Drupal::service('renderer')->renderInIsolation($form);
    $text = strip_tags($html);
    $this->assertStringContainsString('Saved today: 14 table eggs at 12:00 AM · 6 table eggs at 12:00 AM · about 50 birds at 12:00 AM', $text);
    $this->assertStringContainsString('Saved today: 40.5 lb Scratch at 12:00 AM', $text);
    $this->assertStringNotContainsString('99', strip_tags($html));
  }

  /**
   * One egg is an egg, and a death that was matched to a bird is shown too.
   */
  public function testSavedTodayDeath(): void {
    $now = \Drupal::time()->getCurrentTime();
    $id = $this->ducks->id();
    $this->save(['timestamp' => $now - 172800, 'add' => ['bands' => 'red 5, red 6', 'breed' => 'Runner', 'flock' => $id]]);
    $this->save(['timestamp' => $now, 'flocks' => [$id => ['cracked' => '1', 'problem' => ['kind' => 'died', 'band' => 'red 5']]]], RoundRecorder::class);
    $time = date('g:i A', $now);
    $this->assertSame(["flock-$id" => "Saved today: 1 cracked egg at $time · died: Runner Red 5 at $time"], \Drupal::service(RoundSummary::class)->today());
    // Adding or moving a bird isn't part of a round.
    $this->save(['change' => ['what' => 'sold', 'bands' => 'red 6']]);
    $this->assertCount(1, \Drupal::service(RoundSummary::class)->today());
  }

  /**
   * Every count of a day is kept, and they are averaged.
   */
  public function testRunningAverage(): void {
    $now = \Drupal::time()->getCurrentTime();
    $id = $this->ducks->id();
    $register = \Drupal::service(BirdRegister::class);
    $count = fn (int $number, int $ago) => $this->save(['timestamp' => $now - $ago, 'flocks' => [$id => ['count' => (string) $number]]], RoundRecorder::class);
    $average = fn () => $register->average($this->ducks, $now);
    $this->assertNull($average());

    // Without any birds on record it is the plain average: (50 + 52) ÷ 2.
    $count(50, 9 * 3600);
    $count(52, 8 * 3600);
    $this->assertEquals(['average' => 51, 'low' => 50, 'high' => 52, 'counts' => 2, 'recorded' => 0], $average());

    // The number is entered, so the counts before it are over.
    $this->setNumber(52, 6 * 3600);
    $this->assertNull($average());

    // Two people count in one day, and 10 birds are sold in between:
    // 42 + ((50 − 52) + (51 − 52) + (39 − 42)) ÷ 3 = 40.
    $count(50, 5 * 3600);
    $sam = $this->createUser([], 'Sam', TRUE);
    $lee = \Drupal::currentUser()->getAccount();
    $this->setCurrentUser($sam);
    $count(51, 4 * 3600);
    $this->setCurrentUser($lee);
    $this->save(['timestamp' => $now - 3 * 3600, 'sale' => ['birds' => ['number' => '10', 'flock' => $id]]], SaleRecorder::class);
    $count(39, 2 * 3600);
    $this->assertEquals(['average' => 40, 'low' => 39, 'high' => 41, 'counts' => 3, 'recorded' => 42], $average());
    $this->assertCount(5, $this->roundLogs());
    $summary = \Drupal::service(RoundSummary::class);
    $this->assertSame(["count-$id" => 'Average: about 40, from 3 counts (39 to 41). On record: 42.'], $summary->averages());
    // Counts from late yesterday aren't in it just after midnight.
    if (date('Y-m-d', $now) === date('Y-m-d', $now - 4 * 3600)) {
      $this->assertMatchesRegularExpression('/about 51 birds at \d+:\d\d [AP]M by Sam · about 39 birds at \d+:\d\d [AP]M$/', $summary->today()["flock-$id"]);
    }

    // The counts don't change the records.
    $this->assertSame([0, 42], $this->total());
    // Five days after the first two of them, only the last is left.
    $later = $now + 5 * 86400 - 3 * 3600;
    $this->assertSame(1, $register->average($this->ducks, $later)['counts']);
  }

  /**
   * The forms show the numbers, and where to choose a flock.
   */
  public function testForms(): void {
    $html = function (string $id): string {
      $form = \Drupal::formBuilder()->getForm(QuickForm::class, $id);
      return html_entity_decode((string) \Drupal::service('renderer')->renderInIsolation($form));
    };
    $this->assertStringContainsString('sale[birds][flock]', $html('sales'));
    $this->assertStringContainsString('No birds on record', $html('flocks'));
    $this->setNumber(52);
    $this->assertStringContainsString('Farm ducks (52 without bands)', $html('sales'));
    $this->assertStringContainsString('52 = 0 banded + 52 without bands', $html('flocks'));
    $birds = $html('birds');
    $this->assertStringContainsString('add[counted]', $birds);
    $this->assertStringContainsString('Farm ducks without bands', $birds);
    $this->assertStringContainsString('unbanded[number]', $birds);
  }

}
