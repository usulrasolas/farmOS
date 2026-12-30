<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\PurchaseRecorder;
use Drupal\farm_waterfowl\Purchases;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\log\Entity\Log;
use Drupal\log\Entity\LogType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for purchases of feed and supplies. The prices are made up.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class PurchasesTest extends WaterfowlTestBase {

  /**
   * {@inheritdoc}
   */
  protected $quickFormId = 'purchases';

  /**
   * Record purchases.
   */
  protected function buy(array $bought, array $trip = [], string $id = ''): array {
    return \Drupal::service(PurchaseRecorder::class)->record([
      'id' => $id ?: \Drupal::service('uuid')->generate(),
      'bought' => $bought,
      'trip' => $trip,
    ]);
  }

  /**
   * One trip makes one log for each thing, with exact amounts.
   */
  public function testTrip(): void {
    $day = date('Y-m-d', strtotime('-3 days', \Drupal::time()->getCurrentTime()));
    $logs = $this->buy([
      'feed1' => ['feed' => 'Waterfowl', 'bags' => '4', 'size' => '50', 'cost' => '72'],
      'feed2' => ['feed' => 'Scratch', 'bags' => '3', 'size' => '33.35', 'cost' => '$30.02'],
      'feed3' => ['feed' => 'All-Flock', 'size' => '500', 'cost' => '155'],
      'item1' => ['name' => 'Heat lamp bulb', 'number' => '2', 'cost' => '15.98', 'kind' => 'hatching'],
      'item2' => ['name' => 'Straw', 'cost' => '0'],
      'item3' => ['name' => ' ', 'cost' => ''],
    ], ['from' => 'The feed store', 'date' => $day, 'note' => 'With tax']);
    $this->assertSame([
      'Bought 4 × 50 lb Waterfowl, $72.00 ($0.36 a lb) from The feed store',
      'Bought 3 × 33.35 lb Scratch, $30.02 ($0.30 a lb) from The feed store',
      'Bought 500 lb All-Flock, $155.00 ($0.31 a lb) from The feed store',
      'Bought 2 × Heat lamp bulb, $15.98 from The feed store',
      'Bought Straw, $0.00 from The feed store',
    ], array_map(fn ($log) => $log->label(), $logs));
    $this->assertEquals([
      ['Feed bought' => '200.00 lb', 'Cost' => '72.00 USD', 'Bags' => '4 bags'],
      ['Feed bought' => '100.05 lb', 'Cost' => '30.02 USD', 'Bags' => '3 bags'],
      ['Feed bought' => '500.00 lb', 'Cost' => '155.00 USD'],
      ['Cost' => '15.98 USD', 'Items' => '2 items'],
      ['Cost' => '0.00 USD'],
    ], array_map($this->quantities(...), $logs));
    foreach ($logs as $log) {
      $this->assertSame([Purchases::TYPE, 'done', $day, 'The feed store', 'With tax'], [
        $log->bundle(),
        $log->get('status')->value,
        date('Y-m-d', (int) $log->get('timestamp')->value),
        $log->get('purchase_from')->value,
        $log->get('notes')->value,
      ]);
      // It isn't an inventory.
      foreach ($log->get('quantity')->referencedEntities() as $quantity) {
        $this->assertTrue($quantity->get('inventory_adjustment')->isEmpty());
      }
    }
    $this->assertSame(['feed', 'feed', 'feed', 'hatching', 'other'], array_map(fn ($log) => $log->get('purchase_kind')->value, $logs));
  }

  /**
   * Sending the same entry again saves nothing.
   */
  public function testOnce(): void {
    $straw = ['item1' => ['name' => 'Straw', 'cost' => '8']];
    $this->assertCount(1, $this->buy($straw, [], self::ROUND_ID));
    $this->assertCount(0, $this->buy($straw, [], self::ROUND_ID));
    $this->assertCount(1, Log::loadMultiple());
  }

  /**
   * An entry with one mistake is refused as a whole, and says why.
   */
  #[DataProvider('provideRefused')]
  public function testRefused(array $bought, array $trip, string $why): void {
    try {
      $this->buy($bought ? ['item1' => ['name' => 'Straw', 'cost' => '8']] + $bought : [], $trip);
      $this->fail('It should have been refused.');
    }
    catch (InvalidRoundException $e) {
      $this->assertStringContainsString($why, $e->getMessage());
    }
    $this->assertCount(0, Log::loadMultiple());
  }

  /**
   * Provides entries that can't be saved.
   */
  public static function provideRefused(): array {
    $feed = ['feed' => 'Waterfowl', 'bags' => '4', 'size' => '50', 'cost' => '72'];
    return [
      'nothing' => [[], [], 'Nothing was entered'],
      'only the store' => [[], ['from' => 'The feed store'], 'not only where or when'],
      'no feed' => [['feed1' => ['feed' => ''] + $feed], [], 'Pick which feed'],
      'feed off the list' => [['feed1' => ['feed' => 'Gone'] + $feed], [], 'Gone is no longer on the list'],
      'no bags' => [['feed1' => ['bags' => '0'] + $feed], [], 'bags of Waterfowl can’t be 0'],
      'half a bag' => [['feed1' => ['bags' => '1.5'] + $feed], [], 'must be a whole number'],
      'no weight' => [['feed1' => ['size' => ''] + $feed], [], 'how many lb of Waterfowl'],
      'zero weight' => [['feed1' => ['size' => '0.00'] + $feed], [], 'must be a number above 0'],
      'weight in words' => [['feed1' => ['size' => '50 lb'] + $feed], [], 'must be a number above 0'],
      'no cost' => [['feed1' => ['cost' => ''] + $feed], [], 'Enter what Waterfowl cost'],
      'bad cost' => [['feed1' => ['cost' => '7,2'] + $feed], [], 'The cost must be a number'],
      'no name' => [['item2' => ['cost' => '5']], [], 'Enter what you bought'],
      'no cost of an item' => [['item2' => ['name' => 'Shavings']], [], 'Enter what Shavings cost'],
      'feed as supplies' => [['item2' => ['name' => 'Corn', 'cost' => '5', 'kind' => 'feed']], [], 'could not be read'],
      'other part' => [['x' => ['name' => 'Corn', 'cost' => '5']], [], 'could not be read'],
      'future' => [['feed1' => $feed], ['date' => '2999-01-01'], 'in the future'],
    ];
  }

  /**
   * The buttons offer what was bought most often, at the price paid last.
   */
  public function testRecent(): void {
    $feed = ['feed' => 'Waterfowl', 'bags' => '4', 'size' => '33.35'];
    $this->buy(['feed1' => $feed + ['cost' => '60']]);
    $this->buy(['feed1' => $feed + ['cost' => '64.5']]);
    $this->buy(['feed1' => ['feed' => 'Scratch', 'size' => '100', 'cost' => '20'], 'item1' => ['name' => 'Straw', 'cost' => '8']]);
    $this->assertSame([
      'feed' => [
        $feed + ['cost' => '64.50'],
        ['feed' => 'Scratch', 'bags' => '', 'size' => '100', 'cost' => '20.00'],
      ],
      'item' => [
        ['name' => 'Straw', 'number' => '', 'kind' => '', 'cost' => '8.00'],
      ],
    ], \Drupal::service(Purchases::class)->recent());
  }

  /**
   * The form saves without JavaScript, and keeps the feed that was fed apart.
   */
  public function testPlainSubmit(): void {
    $this->submitQuickForm([
      'round_id' => self::ROUND_ID,
      'bought' => ['feed1' => ['feed' => 'Waterfowl', 'bags' => '1', 'size' => '50', 'cost' => '18']],
    ]);
    $logs = Log::loadMultiple();
    $this->assertCount(1, $logs);
    $this->assertSame('Bought 1 × 50 lb Waterfowl, $18.00 ($0.36 a lb)', reset($logs)->label());
    $this->assertNotSame(RoundRecorder::FEED, Purchases::WEIGHT);
  }

  /**
   * A form without a list of feeds says what to do, and still has supplies.
   */
  public function testNoFeeds(): void {
    $this->config('farm_waterfowl.settings')->set('feeds', [])->save();
    $form = \Drupal::service('plugin.manager.quick_form')->createInstance('purchases')->buildForm([], new FormState());
    $this->assertStringContainsString('There are no feeds to pick from yet', (string) $form['feed']['hint']['#markup']);
    $this->assertArrayNotHasKey('first', $form['feed']);
    $this->assertArrayHasKey('first', $form['supplies']);
  }

  /**
   * The update adds the log type and its fields to a site that lacks them.
   */
  public function testUpdate(): void {
    LogType::load(Purchases::TYPE)->delete();
    require_once dirname(__DIR__, 3) . '/farm_waterfowl.post_update.php';
    farm_waterfowl_post_update_purchases();
    farm_waterfowl_post_update_purchases();
    $this->assertNotNull(LogType::load(Purchases::TYPE));
    $this->assertCount(1, $this->buy(['item1' => ['name' => 'Straw', 'cost' => '8']]));
  }

}
