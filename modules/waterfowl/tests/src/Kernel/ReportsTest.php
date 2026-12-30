<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Core\Url;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\Controller\ReportController;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\FlockReports;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\MedicineRecorder;
use Drupal\farm_waterfowl\PurchaseRecorder;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\farm_waterfowl\SaleRecorder;
use Drupal\log\Entity\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that the reports add up what the forms saved.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class ReportsTest extends WaterfowlTestBase {

  /**
   * The farm ducks.
   */
  protected AssetInterface $ducks;

  /**
   * The geese.
   */
  protected AssetInterface $geese;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->ducks = $this->createFlock('Farm ducks');
    $this->geese = $this->createFlock('Geese');
  }

  /**
   * Get noon some days ago, or the current time for today.
   */
  protected function ago(int $days): int {
    $now = \Drupal::time()->getCurrentTime();
    return $days ? (int) strtotime(date('Y-m-d', $now) . " 12:00 -$days days") : $now;
  }

  /**
   * Get a day, as the reports write it.
   */
  protected function day(int $days): string {
    return date('Y-m-d', $this->ago($days));
  }

  /**
   * Save something with one of the recorders.
   */
  protected function save(string $recorder, array $entry, int $days = 0): array {
    return \Drupal::service($recorder)->record(['id' => \Drupal::service('uuid')->generate(), 'timestamp' => $this->ago($days)] + $entry);
  }

  /**
   * Get the reports, without what an earlier call remembered.
   */
  protected function reports(): FlockReports {
    return \Drupal::classResolver(FlockReports::class);
  }

  /**
   * Render the page as text.
   */
  protected function page(string $period = 'week'): string {
    $build = \Drupal::classResolver(ReportController::class)->report(Request::create('/', 'GET', ['period' => $period]));
    $html = (string) \Drupal::service('renderer')->renderInIsolation($build);
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES)));
  }

  /**
   * Test that a blank day, a zero and two rounds on a day are told apart.
   */
  public function testEggs(): void {
    $pair = $this->createFlock('Pair 1');
    $this->assignFlock($pair, $this->geese);
    $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['table' => '25', 'hatching' => '4', 'cracked' => '1']]], 3);
    $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['table' => '0']]], 1);
    $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['table' => '30'], $this->geese->id() => ['hatching' => '1']]]);
    $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['table' => '6'], $pair->id() => ['hatching' => '2']]]);
    // Too long ago.
    $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['table' => '99']]], 9);

    $eggs = $this->reports()->eggs($this->ago(6), $this->ago(0));
    $this->assertSame(['Farm ducks', 'Geese'], array_column($eggs, 'name'));
    $this->assertEquals([$this->day(3) => 30, $this->day(1) => 0, $this->day(0) => 36], $eggs[$this->ducks->id()]['days']);
    $this->assertEquals([$this->day(0) => 3], $eggs[$this->geese->id()]['days']);
    $this->assertEquals(['Geese' => 1, 'Pair 1' => 2], array_map(array_sum(...), array_column($eggs[$this->geese->id()]['nests'], 'days', 'name')));

    $page = $this->page();
    $this->assertStringContainsString('Farm ducks 22 eggs a day 66 eggs, with an entry on 3 of 7 days', $page);
    $this->assertStringContainsString('Nest not known 1 1 Pair 1 2 1', $page);
    $this->assertStringContainsString('Grey means no entry', $page);
    foreach (['month', 'quarter', 'year'] as $period) {
      $this->assertStringContainsString('Eggs a day, as numbers', $this->page($period));
    }

    // A correction shows right away, and a deleted log no longer counts.
    $this->roundLogs()[0]->delete();
    $this->assertStringContainsString('Farm ducks 18 eggs a day 36 eggs, with an entry on 2 of 7 days', $this->page());
  }

  /**
   * Test feed by the flocks that ate together.
   */
  public function testFeed(): void {
    $calls = $this->createFlock('Call ducks');
    $this->config('farm_waterfowl.settings')->set('feed_groups', [
      ['flocks' => [$this->ducks->id(), $this->geese->id()], 'unit' => 'lb'],
      ['flocks' => [$calls->id()], 'unit' => 'lb'],
    ])->save();
    [$both, $alone] = array_keys(\Drupal::service(FeedGroups::class)->load());
    $this->save(RoundRecorder::class, [
      'feed' => [
        $both => [['amount' => '20.5', 'type' => 'Waterfowl'], ['amount' => '5', 'type' => 'Scratch']],
        $alone => [['amount' => '3', 'type' => 'Waterfowl']],
      ],
    ], 2);
    $this->save(RoundRecorder::class, ['feed' => [$both => [['amount' => '30', 'type' => 'Waterfowl']]]]);

    $feed = $this->reports()->feed($this->ago(6), $this->ago(0));
    $this->assertSame(['Call ducks', 'Farm ducks and Geese'], array_column($feed, 'name'));
    $this->assertEquals([$this->day(2) => 25.5, $this->day(0) => 30], $feed[1]['days']);
    $this->assertEquals(['Waterfowl' => 50.5, 'Scratch' => 5], $feed[1]['feeds']);
    $this->assertStringContainsString('Farm ducks and Geese 27.8 lb a day 55.5 lb, with an entry on 2 of 7 days', $this->page());
  }

  /**
   * Test birds on record, estimates and losses.
   */
  public function testBirds(): void {
    $this->save(BirdRecorder::class, ['add' => ['bands' => 'red 1 to 10', 'breed' => 'Runner', 'flock' => $this->ducks->id()]], 5);
    $young = $this->save(IncubationRecorder::class, [
      'brood' => ['breed' => 'Runner', 'hatched' => '12', 'brooder' => '1', 'date' => $this->day(4)],
    ])[0]->get('asset')->entity;
    $this->save(BirdRecorder::class, ['young' => [$young->id() => ['died' => '2']]]);
    $this->save(BirdRecorder::class, ['change' => ['what' => 'died', 'bands' => 'red 1']]);
    $this->save(BirdRecorder::class, ['change' => ['what' => 'missing', 'bands' => 'red 2, red 3']]);
    $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['count' => '9', 'problem' => ['kind' => 'died']]]]);

    $from = $this->ago(6);
    $this->assertSame(['died' => 3, 'missing' => 2], $this->reports()->losses($from, $this->ago(0)));
    $this->assertSame(1, $this->reports()->openDeaths());
    $birds = $this->reports()->birds([$this->ducks, $this->geese], $this->ago(0));
    $this->assertSame(['Farm ducks', NULL], array_map(fn (array $row) => $row['flock']?->label(), $birds));
    $this->assertSame([7, 10], array_column($birds, 'birds'));
    $this->assertSame([9, NULL], array_column($birds, 'count'));
    $this->assertSame(7, array_sum(\Drupal::service(BirdRegister::class)->total($this->ducks, $this->ago(0), $this->ago(0))));

    // One missing bird came back, and the other one was found dead.
    $this->save(BirdRecorder::class, ['change' => ['what' => 'moved', 'bands' => 'red 2, red 3', 'flock' => $this->ducks->id()]]);
    $this->assertSame(['died' => 3, 'missing' => 0], $this->reports()->losses($from, $this->ago(0)));
    $this->save(BirdRecorder::class, ['change' => ['what' => 'died', 'bands' => 'red 3']]);
    $this->assertSame(['died' => 4, 'missing' => 0], $this->reports()->losses($from, $this->ago(0)));

    $page = $this->page();
    // The bird that came back counts for the average only if that was saved in a
    // later second than the count: 8 + (9 − 7), or else 8 + (9 − 8).
    $this->assertMatchesRegularExpression('/Farm ducks 8 about (10|9), 1 count/', $page);
    $this->assertStringContainsString('Not in a flock 10 – All 18', $page);
    $this->assertStringContainsString('1 death report from the daily round is still open', $page);
  }

  /**
   * Test hatches, with the rates of all batches added up first.
   */
  public function testHatches(): void {
    foreach ([['10', '2', '4'], ['30', '3', '24']] as [$eggs, $clear, $hatched]) {
      $batch = $this->save(IncubationRecorder::class, [
        'set' => ['flock' => $this->ducks->id(), 'breed' => 'Runner', 'eggs' => $eggs, 'date' => $this->day(28)],
      ])[0]->get('asset')->entity;
      $this->save(IncubationRecorder::class, ['batches' => [$batch->id() => ['clear' => $clear, 'hatched' => $hatched]]]);
    }
    $this->assertCount(2, $this->reports()->hatches($this->ago(6), $this->ago(0)));
    $this->assertCount(0, $this->reports()->hatches($this->ago(6), $this->ago(1)));
    // 35 of 40 eggs were fertile and 28 hatched.
    $this->assertStringContainsString('Eggs set 40 Hatched 28 Fertility 87.5% Hatch of fertile 80.0% Hatch of set 70.0%', $this->page());
  }

  /**
   * Test sales, and that a promise doesn't count yet.
   */
  public function testSales(): void {
    $this->save(SaleRecorder::class, ['sale' => ['eggs' => ['number' => '12', 'price' => '5.10']]]);
    $this->save(SaleRecorder::class, ['sale' => ['eggs' => ['number' => '24', 'price' => '10.20']]]);
    $this->save(SaleRecorder::class, ['sale' => ['eggs' => ['number' => '6']]]);
    $this->save(SaleRecorder::class, ['sale' => ['young' => ['who' => 'other', 'number' => '4']]]);
    $this->save(SaleRecorder::class, ['sale' => ['eggs' => ['number' => '99', 'price' => '99']], 'buyer' => ['promise' => $this->day(-2)]]);
    $this->assertSame([
      'table_eggs' => ['number' => 42, 'cents' => 1530, 'sales' => 3, 'unpriced' => 1],
      'young' => ['number' => 4, 'cents' => 0, 'sales' => 1, 'unpriced' => 1],
    ], $this->reports()->sales($this->ago(6), $this->ago(0)));
    $this->assertStringContainsString('Table eggs 42 $15.30 Ducklings, goslings 4 – All $15.30 2 sales have no price', $this->page());
  }

  /**
   * Test spending, where a feed's cost a pound is weighted by the pounds.
   */
  public function testSpending(): void {
    $this->save(PurchaseRecorder::class, ['bought' => ['feed1' => ['feed' => 'Waterfowl', 'bags' => '1', 'size' => '50', 'cost' => '20.10']]]);
    $this->save(PurchaseRecorder::class, [
      'bought' => [
        'feed1' => ['feed' => 'Waterfowl', 'bags' => '3', 'size' => '50', 'cost' => '51.90'],
        'feed2' => ['feed' => 'Scratch', 'size' => '100', 'cost' => '30'],
      ],
    ], 2);
    // The averages of the two prices, 0.402 and 0.346, would give 0.374. But
    // 72.00 for 200 lb is 0.36.
    $this->assertStringContainsString('Feed lb Cost Cost a lb Scratch 100 $30.00 $0.30 Waterfowl 200 $72.00 $0.36 All feed 300 $102.00 $0.34 How', $this->page());

    $this->save(PurchaseRecorder::class, [
      'bought' => [
        'item1' => ['name' => 'Bulb', 'number' => '2', 'cost' => '15.98', 'kind' => 'hatching'],
        'item2' => ['name' => 'Straw', 'cost' => '8', 'kind' => 'bedding'],
      ],
    ]);
    // Before the period, so it doesn't count.
    $this->save(PurchaseRecorder::class, ['bought' => ['item1' => ['name' => 'Old', 'cost' => '99']]], 20);
    $this->assertStringContainsString('What Cost Feed $102.00 Bedding $8.00 Incubation and brooding $15.98 All $125.98', $this->page());
    // Feed that was bought isn't feed that was fed.
    $this->assertStringContainsString('No feed in this period', $this->page());
  }

  /**
   * Test an empty farm, a wrong period, and what is on hold.
   */
  public function testPage(): void {
    foreach (['week', 'year', 'nonsense'] as $period) {
      $page = $this->page($period);
      foreach (['No eggs in this period', 'No feed in this period', 'No birds are on record yet', 'No batch finished', 'No sale in this period', 'No purchase in this period'] as $text) {
        $this->assertStringContainsString($text, $page);
      }
      $this->assertStringNotContainsString('On hold now', $page);
    }
    $this->save(MedicineRecorder::class, [
      'give' => ['who' => 'flock:' . $this->ducks->id(), 'product' => 'Example', 'once' => '1', 'egg_days' => '5', 'bird_days' => '5', 'source' => 'vet', 'vet' => 'A vet'],
    ]);
    $this->assertStringContainsString('Don’t sell eggs from Farm ducks', $this->page());

    // Someone who may not see logs may not open the page or read a log here.
    $this->assertNotEmpty(Log::loadMultiple());
    $url = Url::fromRoute('farm_waterfowl.reports');
    $this->assertFalse($url->access($this->createUser(['access asset collection'])));
    $this->assertTrue($url->access($this->createUser(['access asset collection', 'access log collection'])));
  }

}
