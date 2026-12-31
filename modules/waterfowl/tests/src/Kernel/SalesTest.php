<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\MedicineRecorder;
use Drupal\farm_waterfowl\SaleRecorder;
use Drupal\farm_waterfowl\Sales;
use Drupal\log\Entity\Log;
use Drupal\log\Entity\LogInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for sales, and for what is on hold when it is sold.
 *
 * The products and the numbers of days to wait are made up.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class SalesTest extends WaterfowlTestBase {

  /**
   * {@inheritdoc}
   */
  protected $quickFormId = 'sales';

  /**
   * The farm ducks.
   */
  protected AssetInterface $ducks;

  /**
   * The call ducks.
   */
  protected AssetInterface $calls;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->ducks = $this->createFlock('Farm ducks');
    $this->calls = $this->createFlock('Call ducks');
  }

  /**
   * Get the date some days from today.
   */
  protected function day(int $days): string {
    return date('Y-m-d', strtotime("$days days", \Drupal::time()->getCurrentTime()));
  }

  /**
   * Record sales.
   */
  protected function sell(array $sale, array $rest = []): array {
    return \Drupal::service(SaleRecorder::class)->record(['id' => \Drupal::service('uuid')->generate(), 'sale' => $sale] + $rest);
  }

  /**
   * Check that a sale is refused and changes nothing, and return why.
   */
  protected function refused(array $sale, array $rest = []): string {
    $before = count(Log::loadMultiple());
    try {
      $this->sell($sale, $rest);
    }
    catch (InvalidRoundException $e) {
      $this->assertCount($before, Log::loadMultiple());
      return $e->getMessage();
    }
    $this->fail('The sale should have been refused.');
  }

  /**
   * Add female runners to the farm ducks ten days ago.
   */
  protected function add(string $bands): void {
    \Drupal::service(BirdRecorder::class)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'timestamp' => strtotime($this->day(-10) . ' 12:00'),
      'add' => ['bands' => $bands, 'breed' => 'Runner', 'flock' => $this->ducks->id(), 'sex' => 'F'],
    ]);
  }

  /**
   * Hatch some young, and get their record.
   */
  protected function hatch(int $number): AssetInterface {
    return \Drupal::service(IncubationRecorder::class)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'brood' => ['breed' => 'Runner', 'hatched' => (string) $number, 'brooder' => '1', 'date' => $this->day(-5)],
    ])[0]->get('asset')->referencedEntities()[0];
  }

  /**
   * Give medicine, with made-up days.
   */
  protected function give(array $values): LogInterface {
    return \Drupal::service(MedicineRecorder::class)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'give' => $values + ['product' => 'Product X', 'egg_days' => '3', 'bird_days' => '3', 'source' => 'vet'],
    ])[0];
  }

  /**
   * Count the banded and unbanded farm ducks.
   */
  protected function total(): array {
    $now = \Drupal::time()->getCurrentTime();
    return array_values(\Drupal::service(BirdRegister::class)->total($this->ducks, $now, $now));
  }

  /**
   * Eggs are sold with only a number, and optionally more.
   */
  public function testEggs(): void {
    [$log] = $this->sell(['eggs' => ['number' => '12']]);
    $this->assertSame(['waterfowl_sale', 'done', 'Sold 12 table eggs'], [$log->bundle(), $log->get('status')->value, $log->label()]);
    $this->assertSame(['Table eggs sold' => '12 eggs'], $this->quantities($log));

    [$log] = $this->sell(
      ['eggs' => ['kind' => 'hatching', 'number' => '6', 'price' => '$7.50', 'flock' => $this->calls->id()]],
      ['buyer' => ['name' => 'Sam', 'note' => 'Wants more in May', 'date' => $this->day(-1)]],
    );
    $this->assertSame('Sold 6 hatching eggs to Sam, $7.50', $log->label());
    $this->assertSame(['Hatching eggs sold' => '6 eggs', 'Price' => '7.50 USD'], $this->quantities($log));
    $this->assertSame(['Sam', 'hatching_eggs', $this->day(-1)], [
      $log->get('buyer')->value,
      $log->get('sale_item')->value,
      date('Y-m-d', (int) $log->get('timestamp')->value),
    ]);
    $this->assertSame('Wants more in May', $log->get('notes')->value);
    $this->assertSame($this->calls->id(), $log->get('asset')->target_id);
  }

  /**
   * A banded bird that is sold leaves its flock, with the price on that log.
   */
  public function testBandedBirds(): void {
    $this->add('1 to 5');
    $logs = $this->sell(['birds' => ['bands' => '2, 3', 'price' => '60']], ['buyer' => ['name' => 'Sam']]);
    $this->assertCount(1, $logs);
    $this->assertSame('Sold: 2 birds, bands 2, 3 to Sam, $60.00', $logs[0]->label());
    $this->assertSame(['Sold' => '2 birds', 'Price' => '60.00 USD'], $this->quantities($logs[0]));
    $this->assertSame('birds', $logs[0]->get('sale_item')->value);
    $this->assertSame([3, 0], $this->total());
    $this->assertStringContainsString('No longer on record: 2', $this->refused(['birds' => ['bands' => '2']]));
  }

  /**
   * Young that are sold come off their head count.
   */
  public function testYoung(): void {
    $young = $this->hatch(8);
    [$log] = $this->sell(['young' => ['who' => $young->id(), 'number' => '3', 'price' => '24']]);
    $this->assertSame("Sold 3 of {$young->label()}, \$24.00", $log->label());
    $this->assertSame('young', $log->get('sale_item')->value);
    $register = \Drupal::service(BirdRegister::class);
    $now = \Drupal::time()->getCurrentTime();
    $this->assertSame(5, $register->read($young, $now)['number']);
    $this->assertStringContainsString('5', $this->refused(['young' => ['who' => $young->id(), 'number' => '6']]));
    $this->sell(['young' => ['who' => $young->id(), 'number' => '5']]);
    $this->assertSame([], $register->young($now));
  }

  /**
   * Birds that were never entered can be sold too.
   */
  public function testNotOnRecord(): void {
    $assets = count(Asset::loadMultiple());
    $logs = $this->sell(['young' => ['who' => 'other', 'number' => '4'], 'birds' => ['flock' => 'other', 'number' => '1', 'price' => '25']]);
    $this->assertSame(['Sold 4 young, not on record', 'Sold 1 adult bird, not on record, $25.00'], array_map(fn ($log) => $log->label(), $logs));
    $this->assertCount($assets, Asset::loadMultiple());
  }

  /**
   * A band that isn't on record can be sold, but not by a slip.
   */
  public function testBandNotOnRecord(): void {
    // Without any banded birds there is nothing to mistake it for.
    $assets = count(Asset::loadMultiple());
    [$log] = $this->sell(['birds' => ['color' => 'Green', 'bands' => '99', 'price' => '20']]);
    $this->assertSame('Sold 1 adult bird, band Green 99, not on record, $20.00', $log->label());
    $this->assertSame('Bands not on record: Green 99', $log->get('notes')->value);
    $this->assertCount($assets, Asset::loadMultiple());

    $this->add('red 1');
    $this->assertStringContainsString('Not on record: Green 98', $this->refused(['birds' => ['bands' => 'green 98']]));
    $this->assertStringContainsString('two sales', $this->refused(['birds' => ['bands' => 'red 1, green 98', 'unlisted' => '1']]));
    $this->assertStringContainsString('band number', $this->refused(['birds' => ['color' => 'Red', 'number' => '1']]));
    [$log] = $this->sell(['birds' => ['bands' => 'green 97, green 98', 'unlisted' => '1']]);
    $this->assertSame('Sold 2 adult birds, bands Green 97, Green 98, not on record', $log->label());
    $this->assertSame([1, 0], $this->total());

    // One that was sold isn't sold again, and a tick doesn't hide a real bird.
    [$log] = $this->sell(['birds' => ['bands' => 'red 1', 'unlisted' => '1']]);
    $this->assertCount(1, $log->get('asset')->referencedEntities());
    $this->assertSame([0, 0], $this->total());
    $this->assertStringContainsString('No longer on record: Red 1', $this->refused(['birds' => ['bands' => 'red 1']]));
  }

  /**
   * A promise keeps a band that isn't on record until it is handed over.
   */
  public function testPromisedBandNotOnRecord(): void {
    [$log] = $this->sell(['birds' => ['bands' => 'green 99']], ['buyer' => ['name' => 'Sam', 'note' => 'Drake', 'promise' => $this->day(2)]]);
    $this->sell([], ['promised' => [$log->id() => ['status' => 'done']]]);
    $log = Log::load($log->id());
    $this->assertSame('Sold 1 adult bird, band Green 99, not on record to Sam', $log->label());
    $this->assertSame("Drake\n\nBands not on record: Green 99", $log->get('notes')->value);
  }

  /**
   * A number that fits two birds is refused, not guessed.
   */
  public function testNumberWithoutColor(): void {
    $this->add('1');
    \Drupal::service(BirdRecorder::class)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'add' => ['bands' => '1', 'color' => 'Red', 'breed' => 'Runner', 'flock' => $this->calls->id()],
    ]);
    foreach ([['bands' => '1'], ['bands' => '1', 'unlisted' => '1']] as $birds) {
      $this->assertStringContainsString('More than one bird has the number 1', $this->refused(['birds' => $birds]));
    }
    $this->assertSame('Sold: Runner 1', $this->sell(['birds' => ['bands' => 'runner 1']])[0]->label());
    $this->assertSame('Sold: Runner Red 1', $this->sell(['birds' => ['bands' => '1']])[0]->label());
  }

  /**
   * The band fields show on a new site too.
   */
  public function testNewSite(): void {
    $form = $this->form('sales')['birds'];
    $this->assertTrue($form['color']['#access']);
    $this->assertSame('sale[birds][bands]', $form['bands']['#name']);
    $this->assertStringContainsString('/quick/birds', (string) $form['empty']['#markup']);
  }

  /**
   * The Birds form makes the same kind of log.
   */
  public function testSoldOnBirdsForm(): void {
    $this->add('1');
    [$log] = \Drupal::service(BirdRecorder::class)->record([
      'id' => self::ROUND_ID,
      'change' => ['what' => 'sold', 'bands' => '1'],
    ]);
    $this->assertSame(['waterfowl_sale', 'birds'], [$log->bundle(), $log->get('sale_item')->value]);
  }

  /**
   * Eggs on hold are refused by the day they were laid.
   */
  public function testEggsOnHold(): void {
    // On hold from day -8 to day -5 + 3 = -2.
    $this->give(['who' => "flock:{$this->ducks->id()}", 'date' => $this->day(-8), 'last' => $this->day(-5)]);
    $eggs = ['number' => '12'];
    // The hold is over, but older eggs may still be in the fridge.
    $this->assertStringContainsString('Farm ducks', $this->refused(['eggs' => $eggs]));
    $this->assertStringContainsString('Product X', $this->refused(['eggs' => $eggs + ['kind' => 'hatching']]));
    $this->refused(['eggs' => $eggs + ['flock' => $this->ducks->id(), 'from' => $this->day(-2)]]);
    $this->assertCount(1, $this->sell(['eggs' => $eggs + ['flock' => $this->ducks->id(), 'from' => $this->day(-1)]]));
    $this->assertCount(1, $this->sell(['eggs' => $eggs + ['to' => $this->day(-9)]]));
    $this->assertCount(1, $this->sell(['eggs' => $eggs + ['flock' => $this->calls->id()]]));

    // It can still be recorded, with a reason that stays on the log.
    [$log] = $this->sell(['eggs' => $eggs], ['hold' => ['why' => 'For pig feed']]);
    $this->assertStringContainsString('Sold on hold: For pig feed', $log->get('notes')->value);
    $this->assertStringContainsString('Product X', $log->get('notes')->value);

    // Eggs can't have been in the fridge longer than the setting.
    $this->config('farm_waterfowl.settings')->set('egg_keep_days', 1)->save();
    $this->assertCount(1, $this->sell(['eggs' => $eggs]));
  }

  /**
   * Birds on hold are refused on both forms.
   */
  public function testBirdsOnHold(): void {
    $this->add('1 to 3');
    $this->give(['bands' => '2', 'once' => '1']);
    $this->assertStringContainsString('Runner 2', $this->refused(['birds' => ['bands' => '1 to 3']]));
    $this->assertStringContainsString('not on record', $this->refused(['birds' => ['flock' => 'other', 'number' => '1']]));
    $birds = \Drupal::service(BirdRecorder::class);
    try {
      $birds->record(['id' => self::ROUND_ID, 'change' => ['what' => 'sold', 'bands' => '2']]);
      $this->fail('The sale should have been refused.');
    }
    catch (InvalidRoundException $e) {
      $this->assertStringContainsString('Sales form', $e->getMessage());
    }
    // A bird that only shares the pen is free, and dying isn't a sale.
    $this->assertCount(1, $this->sell(['birds' => ['bands' => '1']]));
    $this->assertCount(1, $birds->record(['id' => self::ROUND_ID, 'change' => ['what' => 'died', 'bands' => '2']]));

    $young = $this->hatch(4);
    $this->give(['who' => "young:{$young->id()}", 'once' => '1']);
    $sale = ['young' => ['who' => $young->id(), 'number' => '1']];
    $this->assertStringContainsString('Product X', $this->refused($sale));
    [$log] = $this->sell($sale, ['hold' => ['why' => 'The vet agreed']]);
    $this->assertStringContainsString('The vet agreed', $log->get('notes')->value);
  }

  /**
   * A promise changes nothing until it is handed over.
   */
  public function testPromise(): void {
    $this->add('1 to 3');
    $young = $this->hatch(8);
    $logs = $this->sell([
      'eggs' => ['number' => '24', 'price' => '10'],
      'young' => ['who' => $young->id(), 'number' => '3'],
      'birds' => ['bands' => '2', 'price' => '30'],
    ], ['buyer' => ['name' => 'Sam', 'promise' => $this->day(3)]]);
    $this->assertSame(['pending', 'pending', 'pending'], array_map(fn ($log) => $log->get('status')->value, $logs));
    $this->assertSame('Promised 24 table eggs to Sam, $10.00', $logs[0]->label());
    $this->assertSame($this->day(3), date('Y-m-d', (int) $logs[0]->get('timestamp')->value));
    $register = \Drupal::service(BirdRegister::class);
    // Read the clock each time, because a save can fall in the next second.
    $now = fn () => \Drupal::time()->getCurrentTime();
    $this->assertSame([[3, 0], 8], [$this->total(), $register->read($young, $now())['number']]);
    $this->assertCount(3, \Drupal::service(Sales::class)->promised());

    $done = $this->sell([], [
      'promised' => [
        $logs[0]->id() => ['status' => 'done', 'price' => '9'],
        $logs[1]->id() => ['status' => 'done'],
        $logs[2]->id() => ['status' => 'done'],
      ],
    ]);
    $this->assertSame(array_map(fn ($log) => $log->id(), $logs), array_map(fn ($log) => $log->id(), $done));
    $this->assertSame([
      'Sold 24 table eggs to Sam, $9.00',
      "Sold 3 of {$young->label()} to Sam",
      'Sold: Runner 2 to Sam, $30.00',
    ], array_map(fn ($log) => $log->label(), $done));
    $this->assertSame(['Sold' => '1 birds', 'Price' => '30.00 USD'], $this->quantities($done[2]));
    $this->assertSame([[2, 0], 5], [$this->total(), $register->read($young, $now())['number']]);
    $this->assertSame($this->day(0), date('Y-m-d', (int) $done[0]->get('timestamp')->value));
    $this->assertCount(0, \Drupal::service(Sales::class)->promised());
    $this->assertStringContainsString('no longer', $this->refused([], ['promised' => [$logs[0]->id() => ['status' => 'done']]]));
  }

  /**
   * A promise says so when the birds are gone or promised twice.
   */
  public function testPromiseGone(): void {
    $this->add('1 to 2');
    $young = $this->hatch(8);
    $promise = fn (array $sale, int $days) => $this->sell($sale, ['buyer' => ['promise' => $this->day($days)]])[0]->id();
    $first = $promise(['birds' => ['bands' => '1']], 1);
    $second = $promise(['birds' => ['bands' => '1']], 2);
    $five = $promise(['young' => ['who' => $young->id(), 'number' => '5']], 1);
    $four = $promise(['young' => ['who' => $young->id(), 'number' => '4']], 2);
    $gone = fn () => array_map(fn (array $promise) => implode('; ', $promise['gone']), \Drupal::service(Sales::class)->promised());

    $lines = $gone();
    $this->assertSame(['', ''], [$lines[$first], $lines[$five]]);
    $this->assertSame('Runner 1 is promised to someone else first', $lines[$second]);
    // 8 - 5 = 3, which is less than 4.
    $this->assertStringContainsString('there are 8 of', $lines[$four]);

    $this->sell(['birds' => ['bands' => '1']]);
    $this->assertSame('Runner 1 is no longer on record', $gone()[$first]);
    $this->assertStringContainsString('no longer on record', (string) \Drupal::service('renderer')->renderInIsolation($this->form('sales')['promised'][$first]['holds']));
  }

  /**
   * A promise can be called off.
   */
  public function testPromiseCalledOff(): void {
    [$log] = $this->sell(['eggs' => ['number' => '12']], ['buyer' => ['promise' => $this->day(0)]]);
    $this->sell([], ['promised' => [$log->id() => ['status' => 'off']]]);
    $this->assertSame('abandoned', Log::load($log->id())->get('status')->value);
  }

  /**
   * A hold counts when something is promised and when it is handed over.
   */
  public function testPromiseAndHold(): void {
    $this->add('1');
    $promise = fn (int $days) => ['buyer' => ['promise' => $this->day($days)]];
    [$eggs] = $this->sell(['eggs' => ['number' => '12']], $promise(1));
    [$bird] = $this->sell(['birds' => ['bands' => '1']], $promise(1));
    // The treatment starts after the promise.
    $this->give(['bands' => '1', 'once' => '1']);
    $this->assertStringContainsString('Farm ducks', $this->refused([], ['promised' => [$eggs->id() => ['status' => 'done']]]));
    $this->assertStringContainsString('Runner 1', $this->refused([], ['promised' => [$bird->id() => ['status' => 'done']]]));
    $this->assertNotEmpty(\Drupal::service(Sales::class)->promised()[$eggs->id()]['holds']);
    $this->sell([], ['promised' => [$eggs->id() => ['status' => 'done', 'flock' => $this->calls->id()]]]);

    // Day 3 is the last one on hold, so there can be free eggs on day 4.
    $this->refused(['eggs' => ['number' => '12']], $promise(3));
    $this->assertCount(1, $this->sell(['eggs' => ['number' => '12']], $promise(4)));
  }

  /**
   * The amounts sold most often come first.
   */
  public function testRecent(): void {
    $this->sell(['eggs' => ['number' => '30', 'price' => '12']]);
    $this->sell(['eggs' => ['number' => '12', 'price' => '5']]);
    $this->sell(['eggs' => ['number' => '12', 'price' => '5']]);
    $recent = \Drupal::service(Sales::class)->recent();
    $this->assertSame(['kind' => '', 'number' => '12', 'price' => '5.00', 'flock' => ''], $recent[0]);
    $this->assertSame('30', $recent[1]['number']);
  }

  /**
   * Entries that don't make sense are refused.
   */
  public function testRefused(): void {
    $this->assertStringContainsString('Nothing', $this->refused([]));
    $this->assertStringContainsString('what you sold', $this->refused([], ['buyer' => ['name' => 'Sam']]));
    $this->assertStringContainsString('how many', $this->refused(['eggs' => ['price' => '5']]));
    $this->assertStringContainsString('how many', $this->refused(['eggs' => ['number' => '0']]));
    foreach (['5,50', '-5', 'five', '5.555'] as $price) {
      $this->assertStringContainsString('price', $this->refused(['eggs' => ['number' => '12', 'price' => $price]]));
    }
    $this->assertStringContainsString('past', $this->refused(['eggs' => ['number' => '12']], ['buyer' => ['promise' => $this->day(-1)]]));
    foreach ([$this->day(SaleRecorder::MAX_PROMISE + 2), '9999-12-31'] as $day) {
      $this->assertStringContainsString('Check the year', $this->refused(['eggs' => ['number' => '12']], ['buyer' => ['promise' => $day]]));
    }
    $this->assertStringContainsString('Choose', $this->refused(['young' => ['number' => '2']]));
    $this->assertStringContainsString('first egg', $this->refused(['eggs' => ['number' => '12', 'from' => $this->day(-1), 'to' => $this->day(-3)]]));
  }

  /**
   * A resend saves nothing new.
   */
  public function testResend(): void {
    $entry = ['id' => self::ROUND_ID, 'sale' => ['eggs' => ['number' => '12']]];
    $recorder = \Drupal::service(SaleRecorder::class);
    $this->assertCount(1, $recorder->record($entry));
    $this->assertCount(0, $recorder->record($entry));
  }

  /**
   * The form saves without JavaScript, and shows holds and promises.
   */
  public function testForm(): void {
    $this->give(['who' => "flock:{$this->ducks->id()}", 'once' => '1']);
    $this->submitQuickForm([
      'round_id' => self::ROUND_ID,
      'sale' => ['eggs' => ['number' => '24', 'flock' => $this->calls->id()]],
      'buyer' => ['name' => 'Sam', 'promise' => $this->day(0)],
    ]);
    $this->assertSame([], \Drupal::messenger()->messagesByType('error'));
    $render = function (string $id): string {
      $form = $this->form($id);
      return (string) \Drupal::service('renderer')->renderInIsolation($form);
    };
    $html = $render('sales');
    $this->assertStringContainsString('Don’t sell eggs from Farm ducks', $html);
    $this->assertStringContainsString('Promised 24 table eggs to Sam', $html);
    $this->assertStringContainsString('Promised 24 table eggs to Sam', $render('daily_round'));
  }

  /**
   * Build a quick form.
   */
  protected function form(string $id): array {
    return \Drupal::formBuilder()->getForm(QuickForm::class, $id);
  }

}
