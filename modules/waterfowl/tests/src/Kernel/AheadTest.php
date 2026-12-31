<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\Controller\AheadController;
use Drupal\farm_waterfowl\ForSale;
use Drupal\farm_waterfowl\Form\NightForm;
use Drupal\farm_waterfowl\Form\WaterfowlSettingsForm;
use Drupal\farm_waterfowl\HatchPlan;
use Drupal\farm_waterfowl\Holds;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\LossWatch;
use Drupal\farm_waterfowl\MedicineRecorder;
use Drupal\farm_waterfowl\Night;
use Drupal\farm_waterfowl\Reminders;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\farm_waterfowl\SaleRecorder;
use Drupal\log\Entity\Log;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests what can be sold, unusual deaths, the hatch planner and the night.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class AheadTest extends WaterfowlTestBase {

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
   * Hatch some young some days ago, and get their record.
   */
  protected function hatch(int $number, int $days, string $breed = 'Runner'): AssetInterface {
    return $this->save(IncubationRecorder::class, [
      'brood' => ['breed' => $breed, 'hatched' => (string) $number, 'brooder' => '1', 'date' => $this->day(-$days)],
    ])[0]->get('asset')->referencedEntities()[0];
  }

  /**
   * The list has eggs and young with prices, without what was promised.
   */
  public function testForSale(): void {
    $list = \Drupal::service(ForSale::class);
    $this->assertSame([], $list->read()['lines']);
    $this->assertStringContainsString('counted', implode(' ', $list->read()['notes']));

    $this->config('farm_waterfowl.settings')->set('prices', [
      ['kind' => 'table_eggs', 'breed' => '', 'weeks' => 0, 'price' => '5', 'per' => 12],
      ['kind' => 'young', 'breed' => '', 'weeks' => 0, 'price' => '6.50', 'per' => 1],
      ['kind' => 'young', 'breed' => 'Runner', 'weeks' => 3, 'price' => '9', 'per' => 1],
    ])->save();
    $this->save(RoundRecorder::class, ['stock' => ['table' => '60', 'hatching' => '10']], 2);
    $runners = $this->hatch(8, 23);
    $this->hatch(5, 4, 'Toulouse goose');
    $this->hatch(1, 100, 'Call duck');
    $this->assertSame([
      '60 table eggs, $5 for 12',
      '10 hatching eggs',
      '1 young Call duck, 14 weeks old, $6.50 each',
      '8 Runner ducklings, 3 weeks old, $9 each',
      '5 Toulouse goslings, 4 days old, $6.50 each',
    ], $list->read()['lines']);

    $promise = fn (array $sale) => $this->save(SaleRecorder::class, ['sale' => $sale, 'buyer' => ['name' => 'Sam', 'promise' => $this->day(3)]]);
    $promise(['eggs' => ['number' => '12']]);
    $promise(['young' => ['who' => $runners->id(), 'number' => '3']]);
    $lines = $list->read()['lines'];
    $this->assertSame('48 table eggs, $5 for 12', $lines[0]);
    $this->assertSame('5 Runner ducklings, 3 weeks old, $9 each', $lines[3]);
    $this->assertStringNotContainsString('Sam', $list->text());
    $this->assertStringStartsWith('For sale on ' . date('D, M j') . ":\n- 48 table eggs", $list->text());

    // This goes into a text box, so it is plain text.
    $breed = Term::load($runners->get('animal_type')->target_id);
    $breed->set('name', 'Bo & "Co"')->save();
    $this->assertStringContainsString('5 Bo & "Co" ducklings', $list->text());
    $breed->set('name', 'Runner')->save();

    // All of them are promised.
    $promise(['young' => ['who' => $runners->id(), 'number' => '5']]);
    $this->assertStringNotContainsString('Runner', $list->text());
  }

  /**
   * What is on hold isn't offered, and the page says what was left out.
   */
  public function testForSaleHolds(): void {
    $list = \Drupal::service(ForSale::class);
    $round = fn (string $eggs, float $days) => $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['table' => $eggs]]], $days);
    $calls = $this->createFlock('Call ducks');
    $round('20', 6);
    $this->save(RoundRecorder::class, ['stock' => ['table' => '30']], 5);
    $this->save(RoundRecorder::class, ['flocks' => [$calls->id() => ['table' => '4']]], 2);
    $round('9', 2);
    $young = $this->hatch(6, 10);
    $give = fn (string $who, float $days) => $this->save(MedicineRecorder::class, [
      'give' => ['who' => $who, 'once' => '1', 'product' => 'Product X', 'egg_days' => '3', 'bird_days' => '3', 'source' => 'vet'],
    ], $days);
    $this->assertSame('43 table eggs', $list->read()['lines'][0]);
    $give("flock:{$this->ducks->id()}", 3);
    // The 9 of the treated ducks are left out, and those before it are not.
    $this->assertSame('34 table eggs', $list->read()['lines'][0]);
    $this->assertStringContainsString('9 table eggs', implode(' ', $list->read()['notes']));

    $give("young:{$young->id()}", 0);
    $this->assertStringNotContainsString('Runner', $list->text());
    $this->assertStringContainsString($young->label(), implode(' ', array_map(strval(...), $list->read()['notes'])));
  }

  /**
   * Prices are only for those who may see money.
   */
  public function testForSaleAccess(): void {
    \Drupal::service('router.builder')->rebuild();
    $url = Url::fromRoute('farm_waterfowl.for_sale');
    $this->assertTrue($url->access());
    $this->setUpCurrentUser([], ['access asset collection', 'access log collection', 'view any asset', 'view any log']);
    $this->assertFalse($url->access(\Drupal::currentUser()->getAccount()));
    $this->assertTrue(Url::fromRoute('farm_waterfowl.plan')->access(\Drupal::currentUser()->getAccount()));
    $this->assertFalse(Url::fromRoute('farm_waterfowl.plan')->access(new AnonymousUserSession()));
  }

  /**
   * More deaths than usual give a warning, and predators don't count.
   */
  public function testUnusualDeaths(): void {
    $watch = \Drupal::service(LossWatch::class);
    $this->save(BirdRecorder::class, ['unbanded' => ['flock' => $this->ducks->id(), 'number' => '60']], 95);
    $died = fn (float $days, string $number, string $cause = '') => $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['problem' => ['kind' => 'died', 'number' => $number, 'cause' => $cause]]]], $days);
    // 6 in the 90 days before is 0.47 in 7 days, so 4 are unusual.
    $died(94, '3');
    $died(50, '3');
    $died(20, '20', 'predator');
    $died(5, '2');
    $died(4, '9', 'predator');
    $died(2, '1', 'illness');
    $this->assertNull($watch->warning());
    $died(0, '1');
    $this->assertSame('4 birds died in 7 days, not counting predators. About 0.5 is usual, and by chance it is 4 or more less than once in 100 weeks. Ask a vet, or call the USDA at 1-866-536-7593.', (string) $watch->warning());
    $lines = array_map(fn (array $line) => (string) ($line['#markup'] ?? $line['#title']), \Drupal::service(Reminders::class)->build(FALSE));
    $this->assertStringStartsWith('4 birds died', $lines[0]);
  }

  /**
   * A death that was only reported counts too.
   */
  public function testReportedDeaths(): void {
    $watch = \Drupal::service(LossWatch::class);
    // There are no birds on record to take these from.
    [$log] = $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['problem' => ['kind' => 'died', 'number' => '2']]]]);
    $this->assertSame('pending', $log->get('status')->value);
    $this->assertSame('2 birds died in 7 days, not counting predators. The records are too short to say what is usual. Ask a vet, or call the USDA at 1-866-536-7593.', (string) $watch->warning());
    $log->set('loss_cause', 'predator')->save();
    $this->assertNull($watch->warning());
  }

  /**
   * Without a death before, there is no usual number to name.
   */
  public function testNoDeathsBefore(): void {
    $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['count' => '40']]], 47);
    $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['problem' => ['kind' => 'died', 'number' => '2']]]]);
    $this->assertStringContainsString('predators. None died in the 40 days before that. Ask', (string) \Drupal::service(LossWatch::class)->warning());
  }

  /**
   * Young that hatched today have no age yet.
   */
  public function testHatchedToday(): void {
    $this->hatch(4, 0);
    $this->assertSame(['4 Runner ducklings, hatched today'], \Drupal::service(ForSale::class)->read()['lines']);
  }

  /**
   * The planner's page works before there are enough hatches to go by.
   */
  public function testPlanPageWithFewHatches(): void {
    $page = function (): string {
      $request = new Request(['number' => '12', 'breed' => 'Runner', 'day' => $this->day(60)]);
      $build = \Drupal::classResolver(AheadController::class)->plan($request);
      return (string) \Drupal::service('renderer')->renderInIsolation($build);
    };
    $this->assertStringContainsString('Set the Runner eggs by', $page());
    $batch = $this->save(IncubationRecorder::class, ['set' => ['flock' => $this->ducks->id(), 'breed' => 'Runner', 'eggs' => '15', 'date' => $this->day(-40)]])[0]->get('asset')->entity;
    $this->save(IncubationRecorder::class, ['batches' => [$batch->id() => ['hatched' => '10', 'date' => $this->day(-12)]]]);
    $html = $page();
    $this->assertStringContainsString('Set the Runner eggs by', $html);
    $this->assertStringContainsString('at least 30 eggs', $html);
  }

  /**
   * The planner says how many eggs to set, and when.
   */
  public function testPlan(): void {
    $plan = \Drupal::service(HatchPlan::class);
    $day = $this->day(60);
    $read = $plan->read('Runner', 12, $day);
    $this->assertNull($read['eggs']);
    $this->assertSame($this->day(32), $read['set']);
    $this->assertFalse($read['late']);
    $this->assertSame($this->day(28), $plan->read('Runner', 12, $this->day(27))['earliest']);
    $this->assertTrue($plan->read('Runner', 12, $this->day(27))['late']);
    $this->assertFalse($plan->read('Runner', 12, $this->day(28))['late']);
    $this->assertNull($plan->read('Moa', 12, $day));

    $batch = function (string $breed, int $eggs, int $hatched): void {
      $asset = $this->save(IncubationRecorder::class, ['set' => ['flock' => $this->ducks->id(), 'breed' => $breed, 'eggs' => (string) $eggs, 'date' => $this->day(-40)]])[0]->get('asset')->entity;
      $this->save(IncubationRecorder::class, ['batches' => [$asset->id() => ['hatched' => (string) $hatched, 'date' => $this->day(-12)]]]);
    };
    $batch('Call duck', 100, 50);
    $read = $plan->read('Runner', 12, $day);
    $this->assertSame([100, 50, FALSE], [$read['of'], $read['hatched'], $read['same']]);
    $batch('Runner', 100, 73);
    $read = $plan->read('Runner', 12, $day);
    $this->assertSame([100, 73, TRUE], [$read['of'], $read['hatched'], $read['same']]);
    $this->assertSame(24, $read['eggs']);

    $page = AheadController::create($this->container)->plan(new Request(['breed' => 'Runner', 'number' => '12', 'day' => $day]));
    $text = (string) \Drupal::service('renderer')->renderInIsolation($page);
    $this->assertStringContainsString('Set 24 Runner eggs', $text);
    foreach ([['breed' => ['x'], 'number' => 'a', 'day' => '2026-13-45'], ['breed' => '<b>', 'number' => '-1', 'day' => []], []] as $query) {
      $page = AheadController::create($this->container)->plan(new Request($query));
      $this->assertStringNotContainsString('Set ', strip_tags((string) \Drupal::service('renderer')->renderInIsolation($page)));
    }
  }

  /**
   * The place of the farm needs both numbers, or none.
   */
  public function testPlace(): void {
    $submit = function (string $latitude, string $longitude): array {
      $state = (new FormState())->setValues(['feeds' => 'Corn', 'feed_groups' => [], 'latitude' => $latitude, 'longitude' => $longitude]);
      \Drupal::formBuilder()->submitForm(WaterfowlSettingsForm::class, $state);
      return array_keys($state->getErrors());
    };
    $place = fn () => \Drupal::service(Night::class)->place();
    $this->assertSame([], $submit('40.5', '-100.5'));
    $this->assertSame([40.5, -100.5], $place());
    $this->assertSame(['longitude'], $submit('40.5', ''));
    $this->assertSame(['latitude'], $submit('95', '-100.5'));
    // Zero is a place too.
    $this->assertSame([], $submit('0', '10'));
    $this->assertSame([0.0, 10.0], $place());
    $this->assertSame([], $submit('', ''));
    $this->assertNull($place());
  }

  /**
   * After sunset the dashboard asks whether the birds are shut in.
   */
  public function testNight(): void {
    $at = function (string $time): Night {
      $mock = $this->createMock(TimeInterface::class);
      $mock->method('getCurrentTime')->willReturn(strtotime($time));
      $mock->method('getRequestTime')->willReturn(strtotime($time));
      $this->container->set('datetime.time', $mock);
      foreach ([Night::class, Reminders::class] as $service) {
        $this->container->set($service, NULL);
      }
      return \Drupal::service(Night::class);
    };
    // Without a place there is no sunset to go by.
    $this->assertNull($at('2026-06-21 18:00')->read());

    // Sydney, where the tests are. The sun sets at 16:54, and rises at 7:00.
    $this->config('farm_waterfowl.settings')->set('latitude', -33.87)->set('longitude', 151.21)->save();
    $states = [];
    foreach (['2026-06-21 13:00', '2026-06-21 16:00', '2026-06-21 17:30', '2026-06-22 02:00', '2026-06-22 09:00'] as $time) {
      $night = $at($time)->read();
      $states[] = [$night['soon'], $night['dark']];
    }
    $this->assertSame([[FALSE, FALSE], [TRUE, FALSE], [TRUE, TRUE], [TRUE, TRUE], [FALSE, FALSE]], $states);
    $asks = fn () => (bool) array_filter(\Drupal::service(Reminders::class)->build(FALSE), fn (array $line) => str_contains((string) ($line['#markup'] ?? ''), 'shut in'));
    $at('2026-06-21 16:00');
    $this->assertFalse($asks());
    $at('2026-06-22 02:00');
    $this->assertTrue($asks());

    // Two taps make one log.
    $at('2026-06-21 17:30');
    for ($tap = 1; $tap <= 2; $tap++) {
      $state = new FormState();
      \Drupal::formBuilder()->submitForm(NightForm::class, $state);
      $this->assertSame([], $state->getErrors());
    }
    $logs = Log::loadMultiple();
    $this->assertCount(1, $logs);
    $log = reset($logs);
    $this->assertSame(['observation', 'done', strtotime('2026-06-21 17:30')], [$log->bundle(), $log->get('status')->value, (int) $log->get('timestamp')->value]);
    $at('2026-06-22 02:00');
    $this->assertFalse($asks());
    // The next evening it asks again.
    $at('2026-06-22 18:00');
    $this->assertTrue($asks());
  }

}
