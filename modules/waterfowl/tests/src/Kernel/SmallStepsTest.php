<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\FlockReports;
use Drupal\farm_waterfowl\Form\WaterfowlSettingsForm;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\PriceList;
use Drupal\farm_waterfowl\RoundRecorder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for steps that a form takes along, and for what the reports add up.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class SmallStepsTest extends WaterfowlTestBase {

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
   * Check that an entry is refused, and return why.
   */
  protected function refused(string $recorder, array $entry): string {
    try {
      $this->save($recorder, $entry);
    }
    catch (InvalidRoundException $e) {
      return $e->getMessage();
    }
    $this->fail('It should have been refused.');
  }

  /**
   * What hatched is in the brooder with the same Save.
   */
  public function testBrooder(): void {
    $set = fn () => $this->save(IncubationRecorder::class, ['set' => ['flock' => $this->ducks->id(), 'breed' => 'Runner', 'eggs' => '20', 'date' => date('Y-m-d', strtotime('-28 days'))]])[0]->get('asset')->entity;
    $register = \Drupal::service(BirdRegister::class);
    $young = function (AssetInterface $batch) use ($register): array {
      $found = array_filter($register->young(\Drupal::time()->getCurrentTime()), fn (array $data) => $data['young']->get('parent')->target_id == $batch->id());
      return array_map(fn (array $data) => [$data['number'], $data['stage']], array_values($found));
    };
    $batch = $set();
    $card = \Drupal::formBuilder()->getForm(QuickForm::class, 'incubation')['batches'][$batch->id()];
    $this->assertTrue($card['brooder']['#default_value']);
    // By itself it says nothing, as it is on from the start.
    $this->assertStringContainsString('Nothing', $this->refused(IncubationRecorder::class, ['batches' => [$batch->id() => ['brooder' => '1']]]));
    $this->save(IncubationRecorder::class, ['batches' => [$batch->id() => ['hatched' => '8', 'more' => '1', 'brooder' => '1']]]);
    $this->assertSame([[8, 'brooder']], $young($batch));
    $this->save(IncubationRecorder::class, ['batches' => [$batch->id() => ['hatched' => '3', 'brooder' => '1']]]);
    $this->assertSame([[11, 'brooder']], $young($batch));

    $other = $set();
    $this->save(IncubationRecorder::class, ['batches' => [$other->id() => ['hatched' => '5', 'brooder' => 0]]]);
    $this->assertSame([[5, 'incubator']], $young($other));
    $none = $set();
    $this->save(IncubationRecorder::class, ['batches' => [$none->id() => ['hatched' => '0', 'brooder' => '1']]]);
    $this->assertSame([], $young($none));
  }

  /**
   * With few birds missing, it is enough to enter those.
   */
  public function testAllSeenExcept(): void {
    $id = $this->ducks->id();
    $this->save(BirdRecorder::class, ['add' => ['bands' => 'red 1 to 5', 'breed' => 'Runner', 'flock' => $id]], 3);
    $check = fn (array $values) => ['checks' => [$id => $values]];
    [$log] = $this->save(BirdRecorder::class, $check(['except' => 'red 2, 4']));
    $this->assertSame('Band check: Farm ducks, 3 of 5 seen', $log->label());
    $this->assertStringContainsString('Not seen: Red 2, Red 4', $log->get('notes')->value);
    [$log] = $this->save(BirdRecorder::class, $check(['all' => '1', 'other' => 'red 9']));
    $this->assertSame('Band check: Farm ducks, 5 of 5 seen, 1 not on the list', $log->label());
    $this->assertStringContainsString('red 7', mb_strtolower($this->refused(BirdRecorder::class, $check(['except' => 'red 7']))));
    $bird = array_key_first(\Drupal::service(BirdRegister::class)->members($this->ducks, time(), time()));
    $this->assertStringContainsString('both', $this->refused(BirdRecorder::class, $check(['except' => 'red 1 to 5', 'seen' => [$bird => '1']])));
  }

  /**
   * The price that fits best is used, and a price can be for a dozen.
   */
  public function testPriceList(): void {
    $list = \Drupal::service(PriceList::class);
    $this->assertNull($list->find('table_eggs'));
    $form_state = (new FormState())->setValues([
      'prices' => [
        ['kind' => 'table_eggs', 'breed' => '', 'weeks' => '', 'price' => '5', 'per' => '12'],
        ['kind' => 'young', 'breed' => '', 'weeks' => '', 'price' => '8.50', 'per' => ''],
        ['kind' => 'young', 'breed' => '', 'weeks' => '4', 'price' => '12', 'per' => '1'],
        ['kind' => 'young', 'breed' => 'Toulouse goose', 'weeks' => '', 'price' => '25', 'per' => '1'],
        ['kind' => '', 'breed' => '', 'weeks' => '', 'price' => '', 'per' => ''],
      ],
    ] + $this->config('farm_waterfowl.settings')->get() + ['feeds' => 'Scratch', 'band_colors' => 'Red']);
    $form_state->setValue('feeds', 'Scratch')->setValue('band_colors', 'Red')->setValue('incubators', []);
    \Drupal::formBuilder()->submitForm(WaterfowlSettingsForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $this->assertSame([5.0, 12], $list->find('table_eggs'));
    $this->assertSame([8.5, 1], $list->find('young', 'Runner', 3));
    $this->assertSame([12.0, 1], $list->find('young', 'Runner', 4));
    $this->assertSame([25.0, 1], $list->find('young', 'Toulouse goose', 9));
    $this->assertNull($list->find('birds', 'Runner'));
    $sales = \Drupal::formBuilder()->getForm(QuickForm::class, 'sales');
    $prices = $sales['#attached']['drupalSettings']['farmWaterfowl']['prices'];
    $this->assertSame([5.0, 12], $prices['eggs']['']);
    $this->assertArrayNotHasKey('hatching', $prices['eggs']);
  }

  /**
   * Losses add up by month, flock and cause.
   */
  public function testLosses(): void {
    $id = $this->ducks->id();
    $calls = $this->createFlock('Call ducks');
    $pen = $this->createPen('Duck house');
    $this->moveFlock($this->ducks, $pen);
    $this->save(BirdRecorder::class, ['add' => ['bands' => 'red 1 to 5', 'breed' => 'Runner', 'flock' => $id]], 3);
    $this->save(BirdRecorder::class, ['count' => [$id => '15']], 3);
    $died = fn (int|string $flock, array $problem) => $this->save(RoundRecorder::class, ['flocks' => [$flock => ['problem' => ['kind' => 'died'] + $problem]]]);
    $died($id, ['band' => 'red 1', 'cause' => 'predator']);
    $died($id, ['number' => '2', 'cause' => 'predator']);
    $died($id, []);
    $this->save(BirdRecorder::class, ['change' => ['bands' => 'red 2', 'what' => 'missing']]);
    $this->save(BirdRecorder::class, ['count' => [$calls->id() => '4']], 2);
    $died($calls->id(), ['cause' => 'illness']);
    $now = \Drupal::time()->getCurrentTime();
    $month = date('Y-m', $now);
    $this->assertSame([
      [$month, 'Call ducks', '', ['illness' => 1]],
      [$month, 'Farm ducks', 'Duck house', ['predator' => 3, '' => 1, 'missing' => 1]],
    ], array_map(array_values(...), \Drupal::service(FlockReports::class)->lossRows($now - 5 * 86400, $now)));
    $this->assertSame(['died' => 5, 'missing' => 1], \Drupal::service(FlockReports::class)->losses($now - 5 * 86400, $now));
  }

  /**
   * Eggs per 100 birds use the head counts of the period.
   */
  public function testEggsPerHundred(): void {
    $id = $this->ducks->id();
    $round = fn (array $values, int $days) => $this->save(RoundRecorder::class, ['flocks' => [$id => $values]], $days);
    $now = \Drupal::time()->getCurrentTime();
    $reports = \Drupal::service(FlockReports::class);
    $this->assertSame([], $reports->headCounts($now - 9 * 86400, $now));
    $round(['table' => '30', 'count' => '38'], 2);
    $round(['table' => '34', 'count' => '42'], 1);
    $this->assertSame([(int) $id => 40.0], $reports->headCounts($now - 9 * 86400, $now));
  }

  /**
   * A price for a breed that was renamed doesn't become one for any breed.
   */
  public function testPriceOfRemovedBreed(): void {
    $this->config('farm_waterfowl.settings')->set('prices', [
      ['kind' => 'young', 'breed' => 'Old name', 'weeks' => 0, 'price' => '25', 'per' => 1],
    ])->save();
    $form = \Drupal::formBuilder()->getForm(WaterfowlSettingsForm::class);
    $this->assertSame('Old name', $form['prices'][0]['breed']['#default_value']);
    $this->assertArrayHasKey('Old name', $form['prices'][0]['breed']['#options']);
    $this->assertArrayNotHasKey('Old name', $form['prices'][1]['breed']['#options']);
  }

}
