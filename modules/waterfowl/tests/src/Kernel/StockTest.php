<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\Holds;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\PurchaseRecorder;
use Drupal\farm_waterfowl\Reminders;
use Drupal\farm_waterfowl\RoundEditor;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\farm_waterfowl\RoundSummary;
use Drupal\farm_waterfowl\SaleRecorder;
use Drupal\farm_waterfowl\Sales;
use Drupal\farm_waterfowl\Stock;
use Drupal\farm_waterfowl\WaitingList;
use Drupal\log\Entity\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for eggs and feed that are left, and for young that aren't hatched yet.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class StockTest extends WaterfowlTestBase {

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
    $this->config('farm_waterfowl.settings')
      ->set('feeds', ['Waterfowl', 'Scratch'])
      ->set('feed_groups', [['flocks' => [(int) $this->ducks->id()], 'unit' => 'lb']])
      ->save();
  }

  /**
   * Record an entry that was made some days ago, and get its logs.
   */
  protected function save(string $recorder, array $entry, float $days = 0): array {
    return \Drupal::service($recorder)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'timestamp' => \Drupal::time()->getCurrentTime() - (int) ($days * 86400),
    ] + $entry);
  }

  /**
   * Get a day before or after today.
   */
  protected function day(int $days): string {
    return Holds::day((int) strtotime(sprintf('%+d days', $days)));
  }

  /**
   * Eggs on hand start at a count, and follow what comes in and goes out.
   */
  public function testEggs(): void {
    $stock = \Drupal::service(Stock::class);
    $id = $this->ducks->id();
    $round = fn (array $eggs, float $days) => $this->save(RoundRecorder::class, ['flocks' => [$id => $eggs]], $days);
    $round(['table' => '500', 'hatching' => '100', 'cracked' => '3'], 9);
    // Nobody knows what became of those, so there is no number yet.
    $this->assertSame([], $stock->eggs());
    $this->save(RoundRecorder::class, ['stock' => ['table' => '60', 'hatching' => '10'], 'flocks' => [$id => ['table' => '30']]], 8);
    $this->assertSame(['table' => 60, 'hatching' => 10], $stock->eggs());
    $round(['table' => '40', 'hatching' => '12'], 7);
    $this->save(SaleRecorder::class, ['sale' => ['eggs' => ['number' => '24']]], 6);
    $this->save(SaleRecorder::class, ['sale' => ['eggs' => ['number' => '6', 'kind' => 'hatching']]], 6);
    $this->save(SaleRecorder::class, ['sale' => ['eggs' => ['number' => '12']], 'buyer' => ['promise' => $this->day(3)]], 6);
    $this->save(IncubationRecorder::class, ['set' => ['flock' => $id, 'breed' => 'Runner', 'eggs' => '11']], 5);
    [$used] = $this->save(RoundRecorder::class, ['stock' => ['used_table' => '4']], 5);
    $this->assertSame('Used: 4 table eggs', $used->label());
    $this->assertSame(['table' => 72, 'hatching' => 5], $stock->eggs());

    // Somebody who may not see sales gets the same number.
    $this->setUpCurrentUser([], ['view any log', 'view any asset', 'view any quantity']);
    // Asked again on purpose, as the records changed in between.
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertSame(['table' => 72, 'hatching' => 5], $stock->eggs());
  }

  /**
   * A count can be corrected from the round, like any other entry.
   */
  public function testCorrected(): void {
    [$log] = $this->save(RoundRecorder::class, ['stock' => ['table' => '60', 'feed' => [Stock::feedKey('Waterfowl') => '82.5']]]);
    $entries = \Drupal::service(RoundSummary::class)->lines()['stock']['entries'];
    $this->assertCount(1, $entries);
    $this->assertStringStartsWith('60 table eggs left, 82.5 lb Waterfowl left at', $entries[0]['text']);
    \Drupal::service(RoundEditor::class)->change(['log' => $log->id(), 'amounts' => ['48', '80']]);
    $this->assertSame(['table' => 48], \Drupal::service(Stock::class)->eggs());
    $this->assertSame(80.0, \Drupal::service(Stock::class)->feed()['Waterfowl']['left']);
    $this->assertSame('Left: 48 table eggs, 80 lb Waterfowl', Log::load($log->id())->label());
    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'daily_round');
    $this->assertStringContainsString('48 table eggs', (string) \Drupal::service('renderer')->renderInIsolation($form['stock']));
    foreach ([['table' => 'x'], ['feed' => ['nothing' => '4']], ['feed' => [Stock::feedKey('Scratch') => '-4']]] as $stock) {
      try {
        $this->save(RoundRecorder::class, ['stock' => $stock]);
        $this->fail('It should have been refused.');
      }
      catch (InvalidRoundException) {
        $this->assertSame(['table' => 48], \Drupal::service(Stock::class)->eggs());
      }
    }
  }

  /**
   * Feed starts at the first purchase or a count, and lasts so many days.
   */
  public function testFeed(): void {
    $key = array_key_first(\Drupal::service(FeedGroups::class)->load());
    $feed = fn (string $amount, string $type, int $days) => $this->save(RoundRecorder::class, ['feed' => [$key => [['amount' => $amount, 'type' => $type]]]], $days);
    $stock = \Drupal::service(Stock::class);
    $feed('10', 'Waterfowl', 12);
    $this->assertSame([], $stock->feed());
    $this->save(PurchaseRecorder::class, ['bought' => ['feed1' => ['feed' => 'Waterfowl', 'bags' => '2', 'size' => '50', 'cost' => '40']]], 10);
    foreach ([10, 9, 8, 6, 5, 4, 3, 2, 1] as $days) {
      $feed('8', 'Waterfowl', $days);
    }
    // Ten days of 8 lb, with the one that nobody entered: 100 − 80 = 20.
    $this->assertSame(['Waterfowl' => ['left' => 20.0, 'days' => 2.5]], $stock->feed());
    $titles = array_map(fn (array $link) => (string) $link['#title'], \Drupal::service(Reminders::class)->build());
    $this->assertContains('Feed runs low? Waterfowl, enough for about 3 days', $titles);

    // A worker sees how long it lasts, and not what was bought.
    $this->setUpCurrentUser([], ['view any log', 'view any asset', 'view any quantity']);
    $line = $stock->lines()['feed'];
    $this->assertSame('Feed, roughly: Waterfowl for about 3 days.', $line);
  }

  /**
   * Young are promised from eggs, and handed over once they hatched.
   */
  public function testWaitingList(): void {
    $id = $this->ducks->id();
    $set = fn (string $eggs, int $days) => $this->save(IncubationRecorder::class, ['set' => ['flock' => $id, 'breed' => 'Runner', 'eggs' => $eggs, 'date' => $this->day(-$days)]])[0]->get('asset')->entity;
    $old = $set('98', 40);
    $this->save(IncubationRecorder::class, ['batches' => [$old->id() => ['hatched' => '79', 'date' => $this->day(-12)]]]);
    $batch = $set('20', 26);
    $waiting = \Drupal::service(WaitingList::class);
    $this->assertSame(['expected' => 16, 'cautious' => 12], $waiting->expected($batch));

    [$first] = $this->save(SaleRecorder::class, ['sale' => ['young' => ['who' => "batch:{$batch->id()}", 'number' => '4', 'price' => '32']], 'buyer' => ['name' => 'Sam']]);
    $this->assertSame("Promised 4 young from {$batch->label()} to Sam, \$32.00", $first->label());
    $this->assertSame('pending', $first->get('status')->value);
    // Without a day, it is for the day that they hatch.
    $this->assertSame($this->day(2), Holds::day((int) $first->get('timestamp')->value));
    $this->assertSame(4, $waiting->promised($batch));
    $gone = fn ($log) => array_map(strval(...), \Drupal::service(Sales::class)->promised()[$log->id()]['gone']);
    $this->assertSame([], $gone($first));
    [$second] = $this->save(SaleRecorder::class, ['sale' => ['young' => ['who' => "batch:{$batch->id()}", 'number' => '10']], 'buyer' => ['promise' => $this->day(5)]]);
    // Asked again on purpose, as the records changed in between.
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertSame([], $gone($first));
    $this->assertSame(['14 are promised for all buyers together, and only 12 can be counted on'], $gone($second));

    $card = \Drupal::formBuilder()->getForm(QuickForm::class, 'incubation')['batches'][$batch->id()];
    $this->assertSame('Expected to hatch: about 16. Count on 12. Promised: 14.', (string) $card['waiting']['#plain_text']);

    $refused = function (array $entry): string {
      try {
        $this->save(SaleRecorder::class, $entry);
      }
      catch (InvalidRoundException $e) {
        return $e->getMessage();
      }
      $this->fail('It should have been refused.');
    };
    $hand = ['promised' => [$first->id() => ['status' => 'done']]];
    $this->assertStringContainsString('hatch', $refused($hand));
    $this->assertStringContainsString('not hatched', $refused(['sale' => ['young' => ['who' => "batch:{$batch->id()}", 'number' => '1']], 'buyer' => ['date' => $this->day(-1)]]));
    $this->assertStringContainsString('left', $refused(['sale' => ['young' => ['who' => "batch:{$batch->id()}", 'number' => '21']]]));

    $this->save(IncubationRecorder::class, ['batches' => [$batch->id() => ['hatched' => '13']]]);
    $this->assertSame([], $gone($first));
    $this->assertStringContainsString('13', $gone($second)[0]);
    [$sold] = $this->save(SaleRecorder::class, $hand);
    $this->assertSame([$first->id(), 'done'], [$sold->id(), $sold->get('status')->value]);
    $this->assertSame('animal', $sold->get('asset')->entity->bundle());
    $this->assertStringStartsWith('Sold 4 of Runner, hatched', $sold->label());
    $this->assertStringContainsString('9', $gone($second)[0]);
  }

}
