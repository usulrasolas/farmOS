<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Core\Url;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\BandLookup;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\Holds;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\Ledger;
use Drupal\farm_waterfowl\MedicineRecorder;
use Drupal\farm_waterfowl\PairReport;
use Drupal\farm_waterfowl\PurchaseRecorder;
use Drupal\farm_waterfowl\Reminders;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\farm_waterfowl\SaleRecorder;
use Drupal\log\Entity\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests for one bird, the tasks, the pairs and the money at a glance.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class OverviewTest extends WaterfowlTestBase {

  /**
   * The geese, with a pair in them.
   */
  protected AssetInterface $geese;

  /**
   * The pair.
   */
  protected AssetInterface $pair;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->geese = $this->createFlock('Geese');
    $this->pair = $this->createFlock('Toulouse pair');
    $this->assignFlock($this->pair, $this->geese);
  }

  /**
   * Record an entry that was made on a day or some days ago, and get its logs.
   */
  protected function save(string $recorder, array $entry, float|string $when = 0): array {
    return \Drupal::service($recorder)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'timestamp' => is_string($when) ? strtotime($when) : \Drupal::time()->getCurrentTime() - (int) ($when * 86400),
    ] + $entry);
  }

  /**
   * One band is enough to see a bird, also one that is gone.
   */
  public function testBandLookup(): void {
    $this->moveFlock($this->geese, $this->createPen('Goose yard'));
    $id = $this->pair->id();
    $this->save(BirdRecorder::class, ['add' => ['bands' => 'red 5, blue 5, red 6', 'breed' => 'Toulouse goose', 'flock' => $id, 'sex' => 'F']], 20);
    $this->save(MedicineRecorder::class, ['give' => ['bands' => 'red 5', 'product' => 'Wormer', 'once' => '1', 'eggs' => '9', 'birds' => '9']], 1);
    $lookup = \Drupal::service(BandLookup::class);
    $names = fn (string $band) => array_map(fn (AssetInterface $bird) => $bird->label(), array_values($lookup->find($band)));
    $this->assertSame(['Toulouse goose Red 5'], $names(' 5 RED '));
    $this->assertSame(['Toulouse goose Blue 5', 'Toulouse goose Red 5'], $names('5'));
    $this->assertSame([], $names('red 7'));
    $this->assertSame([], $names(''));

    $about = $lookup->about(current($lookup->find('red 5')));
    $this->assertSame('On record', (string) $about['status']);
    $this->assertSame('Toulouse goose, female', $about['breed']);
    $this->assertSame('Toulouse pair', $about['flock']->label());
    $this->assertSame('Goose yard', $about['place']);
    $this->assertStringContainsString('Wormer', (string) $about['holds'][0]);
    $this->assertCount(2, $about['history']);
    $this->assertStringContainsString('Wormer', $about['history'][0]->label());

    $this->save(BirdRecorder::class, ['change' => ['bands' => 'red 6', 'what' => 'died']]);
    $about = $lookup->about(current($lookup->find('red 6')));
    $this->assertStringStartsWith('No longer on record. Died', (string) $about['status']);
    // The flock is the one that it was in last.
    $this->assertSame('Toulouse pair', $about['flock']->label());

    $page = $this->page('farm_waterfowl.band', ['band' => 'red 5']);
    $this->assertStringContainsString('Toulouse goose Red 5', $page);
    $this->assertStringContainsString('Goose yard', $page);
    $this->assertStringContainsString('&lt;b&gt;', $this->page('farm_waterfowl.band', ['band' => '<b>']));
  }

  /**
   * A tagged bird knows its parents through the batch it hatched from.
   */
  public function testParents(): void {
    $day = fn (int $days) => date('Y-m-d', strtotime("-$days days"));
    $batch = $this->save(IncubationRecorder::class, ['set' => ['flock' => $this->pair->id(), 'breed' => 'Toulouse goose', 'eggs' => '6', 'date' => $day(90)]])[0]->get('asset')->entity;
    $this->save(IncubationRecorder::class, ['batches' => [$batch->id() => ['hatched' => '4', 'date' => $day(60)]]]);
    $young = \Drupal::entityTypeManager()->getStorage('asset')->loadByProperties(['type' => 'animal']);
    $this->save(BirdRecorder::class, ['young' => [key($young) => ['bands' => 'red 1', 'flock' => $this->geese->id()]]]);
    $lookup = \Drupal::service(BandLookup::class);
    $about = $lookup->about(current($lookup->find('red 1')));
    $this->assertSame(['Toulouse pair'], array_map(fn (AssetInterface $parent) => $parent->label(), $about['parents']));
    $this->assertStringContainsString('8 weeks old', (string) $about['age']);

    // The pair has its eggs and its hatch in one row.
    $year = (int) date('Y', strtotime($day(90)));
    $this->save(RoundRecorder::class, ['flocks' => [$this->pair->id() => ['hatching' => '1']]], $day(91) . ' 12:00');
    $this->save(RoundRecorder::class, ['flocks' => [$this->pair->id() => ['hatching' => '2']]], $day(90) . ' 12:00');
    $rows = \Drupal::service(PairReport::class)->season($year);
    if (date('Y', strtotime($day(91))) == $year) {
      $this->assertSame(3, $rows[$this->pair->id()]['eggs']);
    }
    $this->assertSame([6, 4], [$rows[$this->pair->id()]['set'], $rows[$this->pair->id()]['hatched']]);
    $this->assertStringContainsString('66.7%', $this->page('farm_waterfowl.pairs', ['year' => (string) $year]));
  }

  /**
   * What comes up opens the form where it is done.
   */
  public function testComingUp(): void {
    $batch = $this->save(IncubationRecorder::class, ['set' => ['flock' => $this->pair->id(), 'breed' => 'Toulouse goose', 'eggs' => '6']])[0]->get('asset')->entity;
    $other = Log::create(['type' => 'observation', 'name' => 'Fix the fence', 'status' => 'pending', 'timestamp' => strtotime('-3 days')]);
    $other->save();
    Log::create(['type' => 'observation', 'name' => 'Far away', 'status' => 'pending', 'timestamp' => strtotime('+40 days')])->save();
    $lines = \Drupal::service(Reminders::class)->comingUp();
    $this->assertSame([
      Holds::format(date('Y-m-d', strtotime('-3 days'))) . ': Fix the fence',
      Holds::format(date('Y-m-d', strtotime('+7 days'))) . ": Candle: {$batch->label()}",
    ], array_map(fn (array $line) => (string) $line['#title'], $lines));
    $this->assertSame("/log/{$other->id()}", $lines[0]['#url']->toString());
    $this->assertSame("/quick/incubation#batch-{$batch->id()}", $lines[1]['#url']->toString());
    // What the reminders above it say already isn't said twice.
    \Drupal::entityTypeManager()->getStorage('log')->delete(Log::loadMultiple(\Drupal::entityQuery('log')->accessCheck(FALSE)->condition('incubation_step', 'candle')->execute()));
    $this->assertCount(1, \Drupal::service(Reminders::class)->comingUp());
  }

  /**
   * The months add up, and the file has every sale and purchase.
   */
  public function testMoney(): void {
    $sell = fn (string $day, array $sale, string $buyer = '') => $this->save(SaleRecorder::class, ['sale' => $sale, 'buyer' => ['name' => $buyer]], "$day 12:00");
    $sell('2025-03-02', ['eggs' => ['number' => '12', 'price' => '5.10']], '=SUM(A1)');
    $sell('2025-03-31', ['eggs' => ['number' => '6', 'kind' => 'hatching', 'price' => '12.20']]);
    $sell('2025-05-01', ['eggs' => ['number' => '12']]);
    $sell('2024-12-31', ['eggs' => ['number' => '12', 'price' => '99']]);
    $this->save(PurchaseRecorder::class, ['bought' => ['feed1' => ['feed' => 'Waterfowl', 'bags' => '2', 'size' => '50', 'cost' => '40.05']], 'trip' => ['from' => 'Feed store']], '2025-03-10 12:00');
    $ledger = \Drupal::service(Ledger::class);
    $months = $ledger->months(2025);
    $this->assertSame(['2025-03', '2025-05'], array_keys($months));
    $this->assertSame(['income' => 1730, 'spending' => 4005, 'unpriced' => 0], $months['2025-03']);
    $this->assertSame(['income' => 0, 'spending' => 0, 'unpriced' => 1], $months['2025-05']);

    $lines = array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\r\n", trim($ledger->csv(2025))));
    $this->assertSame(['Date', 'Type', 'What', 'Number', 'Unit', 'Who', 'Income', 'Spending', 'Record'], $lines[0]);
    $this->assertCount(5, $lines);
    // A name that a spreadsheet would run as a formula stays text.
    $this->assertSame(['2025-03-02', 'Sale', 'Table eggs', '12', 'eggs', "'=SUM(A1)", '5.10', ''], array_slice($lines[1], 0, 8));
    $this->assertSame(['2025-03-10', 'Purchase', 'Waterfowl', '100', 'lb', 'Feed store', '', '40.05'], array_slice($lines[2], 0, 8));
    $this->assertSame('', $lines[4][6]);
    $this->assertStringContainsString('-$22.75', $this->page('farm_waterfowl.money', ['year' => '2025']));

    $access = fn () => [Url::fromRoute('farm_waterfowl.money')->access(), Url::fromRoute('farm_waterfowl.money_csv', ['year' => 2025])->access()];
    $this->assertSame([TRUE, TRUE], $access());
    $this->setUpCurrentUser([], ['access asset collection', 'access log collection', 'view any log', 'view any asset']);
    $this->assertSame([FALSE, FALSE], $access());
  }

  /**
   * Render a page of this module.
   */
  protected function page(string $route, array $query): string {
    $request = Request::create(Url::fromRoute($route)->toString(), 'GET', $query);
    $request->setSession(\Drupal::request()->getSession());
    return (string) \Drupal::service('http_kernel')->handle($request)->getContent();
  }

}
