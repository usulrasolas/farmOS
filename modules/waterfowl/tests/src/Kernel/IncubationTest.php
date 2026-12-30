<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\Controller\HatchController;
use Drupal\farm_waterfowl\EggBatches;
use Drupal\farm_waterfowl\Form\WaterfowlSettingsForm;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\log\Entity\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for setting eggs, candling and hatching.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class IncubationTest extends WaterfowlTestBase {

  /**
   * {@inheritdoc}
   */
  protected $quickFormId = 'incubation';

  /**
   * The flock that laid the eggs.
   */
  protected AssetInterface $flock;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->flock = $this->createFlock('Call ducks');
  }

  /**
   * Record an entry.
   */
  protected function record(array $entry): array {
    return \Drupal::service(IncubationRecorder::class)->record($entry + ['id' => \Drupal::service('uuid')->generate()]);
  }

  /**
   * Get the date some days ago.
   */
  protected function daysAgo(int $days): string {
    return (new \DateTimeImmutable("-$days days"))->format('Y-m-d');
  }

  /**
   * Set eggs and get the new batch.
   */
  protected function setEggs(string $eggs, int $days_ago = 0, array $values = []): AssetInterface {
    $logs = $this->record([
      'set' => $values + [
        'flock' => $this->flock->id(),
        'breed' => 'Call duck',
        'eggs' => $eggs,
        'date' => $days_ago ? $this->daysAgo($days_ago) : '',
      ],
    ]);
    $this->assertCount(1, $logs);
    return $logs[0]->get('asset')->entity;
  }

  /**
   * Record something for one batch.
   */
  protected function step(AssetInterface $batch, array $values): array {
    return $this->record(['batches' => [$batch->id() => $values]]);
  }

  /**
   * Get what is known about a batch.
   */
  protected function read(AssetInterface $batch): array {
    return \Drupal::service(EggBatches::class)->read([$batch->id() => $batch])[$batch->id()];
  }

  /**
   * Get the status of each incubation log, in order of ID.
   */
  protected function statuses(): array {
    $statuses = [];
    $logs = Log::loadMultiple();
    ksort($logs);
    foreach ($logs as $log) {
      $statuses[] = $log->get('incubation_step')->value . ' ' . $log->get('status')->value;
    }
    return $statuses;
  }

  /**
   * Setting eggs creates a batch and the steps that are due.
   */
  public function testSet(): void {
    $incubator = $this->createPen('Incubator');
    $batch = $this->setEggs('40', 3, ['incubator' => $incubator->id()]);
    $this->assertSame('egg_batch', $batch->bundle());
    $this->assertSame('Call duck', $batch->get('egg_breed')->entity->label());
    $this->assertEquals($this->flock->id(), $batch->get('parent')->target_id);
    $this->assertStringStartsWith('Call duck from Call ducks, set ', $batch->label());
    $this->assertSame(['set done', 'candle pending', 'lockdown pending', 'hatch pending'], $this->statuses());
    $this->assertEquals([$incubator->id()], array_map(fn ($place) => $place->id(), \Drupal::service('asset.location')->getLocation($batch)));

    $data = $this->read($batch);
    $this->assertSame(40, $data['eggs']);
    $this->assertSame(40, $data['left']);
    $this->assertNull($data['clear']);
    $days = array_map(fn ($log) => EggBatches::days($data['set_on'], (int) $log->get('timestamp')->value), $data['due']);
    $this->assertSame(['candle' => 7, 'lockdown' => 25, 'hatch' => 28], $days);
  }

  /**
   * A clock change between setting and hatching doesn't move a due date.
   */
  public function testClockChange(): void {
    date_default_timezone_set('America/Chicago');
    // Clocks go forward on March 8, 2026 and back on November 1.
    foreach (['2026-03-01' => '2026-03-29', '2026-10-20' => '2026-11-17'] as $set => $hatch) {
      $timestamp = (new \DateTimeImmutable("$set 23:30"))->getTimestamp();
      $logs = $this->record([
        'timestamp' => $timestamp,
        'set' => ['flock' => $this->flock->id(), 'breed' => 'Call duck', 'eggs' => '5'],
      ]);
      $data = $this->read($logs[0]->get('asset')->entity);
      $this->assertSame("$hatch 12:00", date('Y-m-d H:i', (int) $data['due']['hatch']->get('timestamp')->value));
      $this->assertSame(28, EggBatches::days($timestamp, (int) $data['due']['hatch']->get('timestamp')->value));
    }
  }

  /**
   * A batch goes through every step, and its numbers add up.
   */
  public function testWholeHatch(): void {
    $batch = $this->setEggs('300', 28);
    $logs = $this->step($batch, ['clear' => '25', 'stopped' => '4', 'date' => $this->daysAgo(21)]);
    $this->assertStringStartsWith('Candled: Call duck from Call ducks', $logs[0]->label());
    $this->assertStringEndsWith(', 25 clear, 4 stopped growing', $logs[0]->label());
    $this->assertSame(['set done', 'candle done', 'lockdown pending', 'hatch pending'], $this->statuses());

    // Eggs removed at the move are part of that step.
    $this->step($batch, ['clear' => '5', 'moved' => '1', 'date' => $this->daysAgo(3)]);
    $this->assertSame(['set done', 'candle done', 'lockdown done', 'hatch pending'], $this->statuses());
    $data = $this->read($batch);
    $this->assertTrue($data['moved']);
    $this->assertSame([30, 4, 266], [$data['clear'], $data['stopped'], $data['left']]);

    $logs = $this->step($batch, ['hatched' => '230']);
    $this->assertStringStartsWith('Hatched 230 of 300: ', $logs[0]->label());
    $this->assertSame(['set done', 'candle done', 'lockdown done', 'hatch done', 'band pending'], $this->statuses());
    $batch = Asset::load($batch->id());
    $this->assertTrue((bool) $batch->get('archived')->value);
    $data = $this->read($batch);
    $this->assertSame(36, $data['left']);
    $this->assertSame(28, EggBatches::days($data['set_on'], $data['hatched_on']));

    // The young are one record with a head count, traced to the batch.
    $young = array_values(Asset::loadMultiple(\Drupal::entityQuery('asset')->accessCheck(FALSE)->condition('type', 'animal')->execute()));
    $this->assertCount(1, $young);
    $this->assertEquals($batch->id(), $young[0]->get('parent')->target_id);
    $this->assertSame('Call duck', $young[0]->get('animal_type')->entity->label());
    $inventory = \Drupal::service('asset.inventory')->getInventory($young[0], timestamp: time());
    $this->assertCount(1, $inventory);
    $this->assertEquals(230, $inventory[0]['value']);

    // The results page shows the worked example from the workflow spec.
    $build = \Drupal::classResolver(HatchController::class)->results();
    $html = (string) \Drupal::service('renderer')->renderInIsolation($build);
    foreach (['90.0%', '85.2%', '76.7%'] as $rate) {
      $this->assertSame(3, substr_count($html, $rate), $rate);
    }
  }

  /**
   * A hatch that takes days makes one record of the young.
   */
  public function testMoreToCome(): void {
    $batch = $this->setEggs('12', 28);
    $this->step($batch, ['hatched' => '4', 'more' => '1', 'date' => $this->daysAgo(1)]);
    $this->assertFalse((bool) Asset::load($batch->id())->get('archived')->value);
    $this->assertSame(['set done', 'candle abandoned', 'lockdown abandoned', 'hatch pending', 'band pending', 'hatch done'], $this->statuses());

    $logs = $this->step($batch, ['hatched' => '3']);
    $this->assertStringStartsWith('Hatched 7 of 12: ', $logs[0]->label());
    $this->assertSame(7, $this->read($batch)['hatched']);
    $young = \Drupal::entityQuery('asset')->accessCheck(FALSE)->condition('type', 'animal')->execute();
    $this->assertCount(1, $young);
    $this->assertEquals(7, \Drupal::service('asset.inventory')->getInventory(Asset::load(reset($young)), timestamp: time())[0]['value']);
  }

  /**
   * A failed hatch is a result too, and leaves no young.
   */
  public function testNoneHatched(): void {
    $batch = $this->setEggs('12', 28);
    $this->step($batch, ['hatched' => '0']);
    $this->assertTrue((bool) Asset::load($batch->id())->get('archived')->value);
    $this->assertSame(0, (int) \Drupal::entityQuery('asset')->accessCheck(FALSE)->condition('type', 'animal')->count()->execute());
    $this->assertCount(1, \Drupal::service(EggBatches::class)->finished());
  }

  /**
   * Steps can be skipped without leaving tasks open.
   */
  public function testSkippedCandling(): void {
    $batch = $this->setEggs('12', 25);
    $this->step($batch, ['moved' => '1']);
    $this->assertSame(['set done', 'candle abandoned', 'lockdown done', 'hatch pending'], $this->statuses());
    $this->assertNull($this->read($batch)['clear']);

    // Finding none clear is not the same as not looking.
    $this->step($batch, ['clear' => '0']);
    $this->assertSame(0, $this->read($batch)['clear']);
  }

  /**
   * An entry that is sent again is confirmed, even when it closed the batch.
   */
  public function testResend(): void {
    $batch = $this->setEggs('12', 28);
    $entry = ['id' => self::ROUND_ID, 'batches' => [$batch->id() => ['hatched' => '9']]];
    $this->assertCount(1, $this->record($entry));
    $logs = $this->statuses();
    $this->assertSame([], $this->record($entry));
    $this->assertSame($logs, $this->statuses());
    $this->assertSame(9, $this->read($batch)['hatched']);
  }

  /**
   * A refused entry saves nothing and can be sent again with the same ID.
   */
  public function testRefusedEntrySavesNothing(): void {
    $batch = $this->setEggs('12', 7);
    $before = $this->statuses();
    $entry = ['id' => self::ROUND_ID, 'batches' => [$batch->id() => ['clear' => '2']]];
    try {
      $this->record($entry + ['set' => ['flock' => $this->flock->id()]]);
      $this->fail('The entry should have been refused.');
    }
    catch (InvalidRoundException) {
      $this->assertSame($before, $this->statuses());
      $this->assertSame(12, $this->read($batch)['left']);
    }
    $this->assertCount(1, $this->record($entry));
  }

  /**
   * Bad entries for a batch are refused with a reason.
   */
  #[DataProvider('badSteps')]
  public function testBadSteps(array $values, string $message): void {
    $batch = $this->setEggs('12', 7);
    $this->step($batch, ['clear' => '2']);
    $this->expectException(InvalidRoundException::class);
    $this->expectExceptionMessage($message);
    $this->step($batch, $values);
  }

  /**
   * Entries that must be refused, with 10 eggs left of 12 set 7 days ago.
   */
  public static function badSteps(): array {
    $day = fn (int $days) => (new \DateTimeImmutable("$days days"))->format('Y-m-d');
    return [
      'more than are left' => [['clear' => '6', 'stopped' => '5'], 'has left, which is 10'],
      'more hatched than left' => [['hatched' => '11'], 'has left, which is 10'],
      'words' => [['clear' => 'two'], 'must be a whole number'],
      'only a date' => [['date' => $day(-1)], 'not only the date'],
      'more without a number' => [['more' => '1'], 'how many have hatched so far'],
      'before it was set' => [['clear' => '1', 'date' => $day(-9)], 'before the eggs were set'],
      'in the future' => [['clear' => '1', 'date' => $day(2)], 'in the future'],
      'not a date' => [['clear' => '1', 'date' => '2026-02-31'], 'could not be read'],
      'nothing' => [['clear' => '', 'moved' => 0], 'Nothing was entered'],
    ];
  }

  /**
   * A batch needs eggs, a flock and a breed.
   */
  public function testBadSet(): void {
    $good = ['flock' => $this->flock->id(), 'breed' => 'Call duck', 'eggs' => '10'];
    $cases = [
      'how many eggs' => ['eggs' => ''],
      'how many eggs ' => ['eggs' => '0'],
      'Choose the flock' => ['flock' => ''],
      'no longer exists' => ['flock' => '999'],
      'Choose the breed' => ['breed' => ''],
      'breed settings changed' => ['breed' => 'Dodo'],
      'incubator no longer exists' => ['incubator' => $this->flock->id()],
      'more than 100 days ago' => ['date' => $this->daysAgo(101)],
    ];
    foreach ($cases as $message => $values) {
      try {
        $this->record(['set' => $values + $good]);
        $this->fail("Should have been refused: $message");
      }
      catch (InvalidRoundException $e) {
        $this->assertStringContainsString(trim($message), $e->getMessage());
      }
    }
    $this->assertSame([], $this->statuses());
  }

  /**
   * Young that hatched under a parent get a head count, but no hatch rates.
   */
  public function testBrood(): void {
    $batch = $this->setEggs('10', 28);
    $this->step($batch, ['clear' => '1', 'hatched' => '6']);
    $render = function () {
      $build = \Drupal::classResolver(HatchController::class)->results();
      return (string) \Drupal::service('renderer')->renderInIsolation($build);
    };
    $rates = $render();
    $finished = count(\Drupal::service(EggBatches::class)->finished());

    $logs = $this->record(['brood' => ['flock' => $this->flock->id(), 'breed' => 'Call duck', 'hatched' => '5', 'date' => $this->daysAgo(2)]]);
    $young = $logs[0]->get('asset')->entity;
    $this->assertSame("Hatched 5 under Call ducks: {$young->label()}", $logs[0]->label());
    $this->assertSame('Call duck', $young->get('animal_type')->entity->label());
    $this->assertEquals($this->flock->id(), $young->get('parent')->target_id);
    $this->assertSame($rates, $render());
    $this->assertCount($finished, \Drupal::service(EggBatches::class)->finished());
    $this->assertCount(0, \Drupal::service(EggBatches::class)->open());

    // They are outside from the start, and the reminder still comes by age.
    $register = \Drupal::service(BirdRegister::class);
    $data = $register->read($young, time());
    $this->assertSame([5, 'outside', $this->flock->id()], [$data['number'], $data['stage'], $data['flock']->id()]);
    $this->assertSame(61, EggBatches::days(time(), $data['due']));
    $this->assertFalse(BirdRegister::isDue($data, time()));
    $this->assertSame(['banded' => 0, 'unbanded' => 5], $register->total($this->flock, time(), time()));

    // The parents can be unknown, and the young can be taken inside.
    $entry = ['id' => self::ROUND_ID, 'brood' => ['breed' => 'Call duck', 'hatched' => '3', 'brooder' => '1']];
    $logs = $this->record($entry);
    $this->assertSame([], $this->record($entry));
    $young = $logs[0]->get('asset')->entity;
    $this->assertTrue($young->get('parent')->isEmpty());
    $data = $register->read($young, time());
    $this->assertSame([3, 'brooder', NULL], [$data['number'], $data['stage'], $data['flock']]);
    $this->assertSame(63, EggBatches::days(time(), $data['due']));
    $this->assertSame($rates, $render());
  }

  /**
   * A brood needs a number and a breed.
   */
  public function testBadBrood(): void {
    $good = ['flock' => $this->flock->id(), 'breed' => 'Call duck', 'hatched' => '5'];
    $cases = [
      'how many hatched' => ['hatched' => ''],
      'how many hatched ' => ['hatched' => '0'],
      'whole number' => ['hatched' => '2.5'],
      'Choose the breed' => ['breed' => ''],
      'breed settings changed' => ['breed' => 'Dodo'],
      'no longer exists' => ['flock' => '999'],
      'in the future' => ['date' => $this->daysAgo(-2)],
      'more than 100 days ago' => ['date' => $this->daysAgo(101)],
    ];
    foreach ($cases as $message => $values) {
      try {
        $this->record(['brood' => $values + $good]);
        $this->fail("Should have been refused: $message");
      }
      catch (InvalidRoundException $e) {
        $this->assertStringContainsString(trim($message), $e->getMessage());
      }
    }
    $this->assertSame([], $this->statuses());
  }

  /**
   * A finished batch can't be changed by an old page.
   */
  public function testFinishedBatch(): void {
    $batch = $this->setEggs('12', 28);
    $this->step($batch, ['hatched' => '9']);
    $this->expectExceptionMessage('already finished');
    $this->step($batch, ['hatched' => '9']);
  }

  /**
   * A user who may not change assets can't record a hatch.
   */
  public function testAccess(): void {
    $batch = $this->setEggs('12', 28);
    $this->setUpCurrentUser([], ['view any asset', 'create incubation log']);
    $this->expectExceptionMessage('may not change it');
    $this->step($batch, ['hatched' => '9']);
  }

  /**
   * The form lists open batches with the most urgent first.
   */
  public function testForm(): void {
    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'incubation');
    $this->assertTrue($form['set']['#open']);
    $this->assertArrayNotHasKey('incubator', $form['set']);

    $new = $this->setEggs('10');
    $old = $this->setEggs('12', 26);
    $this->step($old, ['clear' => '3']);
    $incubator = $this->createPen('Cabinet');
    $this->config('farm_waterfowl.settings')->set('incubators', [(int) $incubator->id()])->save();

    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'incubation');
    $this->assertFalse($form['set']['#open']);
    $this->assertArrayHasKey($incubator->id(), $form['set']['incubator']['#options']);
    $cards = array_values(array_filter(array_keys($form['batches']), is_numeric(...)));
    $this->assertEquals([$old->id(), $new->id()], $cards);
    $this->assertSame('Day 26 · 9 of 12 eggs left · 75.0% fertile', $form['batches'][$old->id()]['facts']['#plain_text']);
    $this->assertStringEndsWith('1 day ago', (string) $form['batches'][$old->id()]['due']['#plain_text']);
    $this->assertArrayHasKey('hatch', $form['batches'][$old->id()]);
    $this->assertArrayNotHasKey('hatch', $form['batches'][$new->id()]);
    $this->assertArrayNotHasKey('moved', $form['batches'][$new->id()]);
    $this->assertStringStartsWith('Candle: ', (string) $form['batches'][$new->id()]['due']['#plain_text']);
    $this->assertSame('Call duck', $form['#attached']['drupalSettings']['farmWaterfowl']['lastBreeds']->{$this->flock->id()});

    // The form works without JavaScript.
    $this->submitQuickForm([
      'round_id' => self::ROUND_ID,
      'batches' => [$old->id() => ['moved' => 1, 'hatched' => '7']],
      'brood' => ['breed' => 'Call duck', 'hatched' => '4'],
    ]);
    $this->assertTrue((bool) Asset::load($old->id())->get('archived')->value);
    $young = \Drupal::entityQuery('asset')->accessCheck(FALSE)->condition('type', 'animal')->execute();
    $this->assertCount(2, $young);
  }

  /**
   * The settings form changes breeds, and refuses days that are out of order.
   */
  public function testSettingsForm(): void {
    $row = fn (string $name, string $candle, string $lockdown, string $hatch) => [
      'name' => $name,
      'candle' => $candle,
      'lockdown' => $lockdown,
      'hatch' => $hatch,
    ];
    // Rows that a test leaves out keep their old values, so start without any.
    $this->config('farm_waterfowl.settings')->set('breeds', [])->save();
    $submit = function (array $breeds) {
      $form_state = (new FormState())->setValues(['feeds' => 'Scratch', 'feed_groups' => [], 'breeds' => $breeds]);
      \Drupal::formBuilder()->submitForm(WaterfowlSettingsForm::class, $form_state);
      return $form_state->getErrors();
    };
    $this->assertSame([], $submit([$row(' Pilgrim goose ', '8', '26', '29'), $row('', '7', '25', '28')]));
    $this->assertEquals([
      ['name' => 'Pilgrim goose', 'candle' => 8, 'lockdown' => 26, 'hatch' => 29],
    ], $this->config('farm_waterfowl.settings')->get('breeds'));
    $this->assertCount(1, $submit([$row('Pilgrim goose', '8', '30', '29')]));
    $this->assertCount(1, $submit([$row('Pilgrim goose', '8', '26', '29'), $row('pilgrim goose', '8', '26', '29')]));
  }

}
