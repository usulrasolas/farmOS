<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\FlockReports;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\RoundEditor;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\farm_waterfowl\RoundSummary;
use Drupal\log\Entity\Log;
use Drupal\log\Entity\LogInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for rounds of an earlier day, deaths without a band and corrections.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class RoundStreamlineTest extends WaterfowlTestBase {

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
   * Record an entry, of a round unless another recorder is given.
   */
  protected function save(array $entry, string $recorder = RoundRecorder::class): array {
    return \Drupal::service($recorder)->record(['id' => \Drupal::service('uuid')->generate()] + $entry);
  }

  /**
   * Record a round for the farm ducks.
   */
  protected function round(array $values, array $more = []): array {
    return $this->save(['flocks' => [$this->ducks->id() => $values]] + $more);
  }

  /**
   * Count the birds without bands in the farm ducks.
   */
  protected function unbanded(): int {
    $now = \Drupal::time()->getCurrentTime();
    return \Drupal::service(BirdRegister::class)->total($this->ducks, $now, $now)['unbanded'];
  }

  /**
   * Get why something is refused.
   */
  protected function refused(callable $do): string {
    try {
      $do();
    }
    catch (InvalidRoundException $e) {
      return $e->getMessage();
    }
    $this->fail('It should have been refused.');
  }

  /**
   * Load a log as it is stored now.
   */
  protected function stored(LogInterface $log): LogInterface {
    return \Drupal::entityTypeManager()->getStorage('log')->loadUnchanged($log->id());
  }

  /**
   * A round of an earlier day is saved for that day, and blanks stay gaps.
   */
  public function testEarlierDay(): void {
    $now = \Drupal::time()->getCurrentTime();
    $yesterday = date('Y-m-d', strtotime('-1 day', $now));
    $logs = $this->round(['table' => '12'], ['day' => ['date' => $yesterday]]);
    $this->assertCount(1, $logs);
    $this->assertSame("$yesterday 12:00", date('Y-m-d H:i', (int) $logs[0]->get('timestamp')->value));

    // Today is the time of entry.
    $logs = $this->round(['table' => '3'], ['day' => ['date' => date('Y-m-d', $now)]]);
    $this->assertEqualsWithDelta($now, (int) $logs[0]->get('timestamp')->value, 5);

    $summary = \Drupal::service(RoundSummary::class);
    $key = 'flock-' . $this->ducks->id();
    $this->assertStringContainsString('3 table eggs', $summary->today()[$key]);
    $this->assertStringNotContainsString('12 table eggs', $summary->today()[$key]);
    $this->assertSame('Saved ' . date('D, M j', strtotime($yesterday)) . ': 12 table eggs', $summary->today($yesterday)[$key]);

    $this->assertStringContainsString('future', $this->refused(fn () => $this->round(['table' => '1'], ['day' => ['date' => date('Y-m-d', $now + 2 * 86400)]])));
    $this->assertStringContainsString('could not be read', $this->refused(fn () => $this->round(['table' => '1'], ['day' => ['date' => 'soon']])));
    // A slip in the year would put it where nobody finds it.
    $this->assertStringContainsString('more than a year ago', $this->refused(fn () => $this->round(['table' => '1'], ['day' => ['date' => date('Y-m-d', $now - 400 * 86400)]])));
  }

  /**
   * A dead bird without a band comes off the birds without bands.
   */
  public function testDeathWithoutBand(): void {
    $id = $this->ducks->id();
    // Nothing is known about the birds, so the report is all there is.
    $logs = $this->round(['problem' => ['kind' => 'died']]);
    $this->assertSame(['pending'], array_map(fn ($log) => $log->get('status')->value, $logs));

    $this->save(['timestamp' => \Drupal::time()->getCurrentTime() - 60, 'count' => [$id => '10']], BirdRecorder::class);
    $logs = $this->round(['problem' => ['kind' => 'died', 'note' => 'By the pond']]);
    $this->assertCount(1, $logs);
    $this->assertSame('done', $logs[0]->get('status')->value);
    $this->assertSame('Died without bands: 1 of Farm ducks without bands', $logs[0]->label());
    $this->assertSame('By the pond', $logs[0]->get('notes')->value);
    $this->assertSame(9, $this->unbanded());
    $now = \Drupal::time()->getCurrentTime();
    $this->assertSame(1, \Drupal::service(FlockReports::class)->losses($now - 86400, $now)['died']);
    $this->assertStringContainsString('1 died', \Drupal::service(RoundSummary::class)->today()["flock-$id"]);

    // The answer was no, so it stays an open report.
    $logs = $this->round(['problem' => ['kind' => 'died', 'number' => '2', 'keep' => 'yes']]);
    $this->assertSame(['pending'], array_map(fn ($log) => $log->get('status')->value, $logs));
    $this->assertSame(9, $this->unbanded());

    // 12 died and only 9 are on record, so 3 are left to report.
    $logs = $this->round(['problem' => ['kind' => 'died', 'number' => '12']]);
    $this->assertSame(['done', 'pending'], array_map(fn ($log) => $log->get('status')->value, $logs));
    $this->assertSame(['Birds died' => '3 birds'], $this->quantities($logs[1]));
    $this->assertSame(0, $this->unbanded());
  }

  /**
   * With bands and a number, only the birds that have no band are taken off.
   */
  public function testDeathWithAndWithoutBand(): void {
    $id = $this->ducks->id();
    $before = \Drupal::time()->getCurrentTime() - 60;
    $this->save(['timestamp' => $before, 'add' => ['bands' => 'red 1', 'breed' => 'Runner', 'flock' => $id]], BirdRecorder::class);
    $this->save(['timestamp' => $before, 'count' => [$id => '11']], BirdRecorder::class);
    // 4 died: red 1 is found, red 9 isn't known, and 2 have no band.
    $logs = $this->round(['problem' => ['kind' => 'died', 'band' => 'red 1, red 9', 'number' => '4']]);
    $this->assertSame(8, $this->unbanded());
    $this->assertSame(['done', 'done', 'pending'], array_map(fn ($log) => $log->get('status')->value, $logs));
    $this->assertSame('Died: Farm ducks, band Red 9', $logs[2]->label());
    // A band that isn't known says nothing about birds without one.
    $this->round(['problem' => ['kind' => 'died', 'band' => 'red 8']]);
    $this->assertSame(8, $this->unbanded());
  }

  /**
   * The cause of a loss is kept with it, and has to be one of the list.
   */
  public function testCause(): void {
    $id = $this->ducks->id();
    $this->save(['timestamp' => \Drupal::time()->getCurrentTime() - 60, 'count' => [$id => '10']], BirdRecorder::class);
    $logs = $this->round(['problem' => ['kind' => 'died', 'cause' => 'predator', 'number' => '12']]);
    $this->assertSame(['predator', 'predator'], array_map(fn ($log) => $log->get('loss_cause')->value, $logs));
    $this->assertStringContainsString('could not be read', $this->refused(fn () => $this->round(['problem' => ['kind' => 'died', 'cause' => 'aliens']])));
    $this->save(['add' => ['bands' => 'red 1', 'breed' => 'Runner', 'flock' => $id, 'counted' => 'no']], BirdRecorder::class);
    $logs = $this->save(['change' => ['what' => 'died', 'bands' => 'red 1', 'cause' => 'illness']], BirdRecorder::class);
    $this->assertSame('illness', $logs[0]->get('loss_cause')->value);
  }

  /**
   * The flocks are in the order of the settings, and new ones come last.
   */
  public function testOrder(): void {
    $calls = $this->createFlock('Call ducks');
    $geese = $this->createFlock('Geese');
    $names = fn () => array_map(fn (array $item) => $item['flock']->label(), \Drupal::service(FlockList::class)->load());
    $this->assertSame(['Call ducks', 'Farm ducks', 'Geese'], $names());
    $this->config('farm_waterfowl.settings')->set('flock_order', [(int) $geese->id(), (int) $this->ducks->id()])->save();
    $this->assertSame(['Geese', 'Farm ducks', 'Call ducks'], $names());
    $this->assertNotNull($calls->id());
  }

  /**
   * Eggs come first until noon, and feed after it.
   */
  public function testNextOnTop(): void {
    $this->config('farm_waterfowl.settings')->set('feed_groups', [['flocks' => [(int) $this->ducks->id()], 'unit' => 'lb']])->save();
    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'daily_round');
    $feed_first = $form['feed']['#weight'] < $form['flocks']['#weight'];
    $this->assertSame((int) date('G', \Drupal::time()->getCurrentTime()) >= 12, $feed_first);
  }

  /**
   * A flock without birds is one line, but never when it is still in use.
   */
  public function testEmptyFlock(): void {
    $sick = $this->createFlock('Sick pen');
    $card = fn () => \Drupal::formBuilder()->getForm(QuickForm::class, 'daily_round')['flocks'][$sick->id()];
    // No flock has its birds entered yet, so nothing is folded.
    $this->assertSame('fieldset', $card()['#type']);
    $this->save(['count' => [$this->ducks->id() => '10']], BirdRecorder::class);
    $this->assertSame('details', $card()['#type']);
    $this->assertStringContainsString('Sick pen', (string) $card()['#title']);
    $this->assertStringContainsString('no birds on record', (string) $card()['#title']);
    $this->assertArrayHasKey('eggs', $card());
    $this->save(['flocks' => [$sick->id() => ['table' => '1']]]);
    $this->assertSame('fieldset', $card()['#type']);
  }

  /**
   * An entry of today can be changed, and its name follows.
   */
  public function testChangeEntry(): void {
    $editor = \Drupal::service(RoundEditor::class);
    [$eggs, $count] = $this->round(['table' => '42', 'cracked' => '1', 'count' => '60']);
    $key = 'flock-' . $this->ducks->id();
    $entries = \Drupal::service(RoundSummary::class)->entries()[$key];
    $this->assertSame((int) $eggs->id(), $entries[0]['id']);
    $this->assertSame([['Table eggs', '42'], ['Cracked eggs', '1']], array_map(fn (array $field) => [$field['label'], $field['value']], $entries[0]['fields']));
    $this->assertTrue($entries[0]['removable']);

    $editor->change(['log' => $eggs->id(), 'amounts' => ['24', '0']]);
    $eggs = $this->stored($eggs);
    $this->assertSame('Eggs: Farm ducks, 24 table, 0 cracked', $eggs->label());
    $this->assertSame(['Table eggs' => '24 eggs', 'Cracked eggs' => '0 eggs'], $this->quantities($eggs));
    $editor->change(['log' => $count->id(), 'amounts' => ['58']]);
    $this->assertSame('Estimated count: Farm ducks, about 58', $this->stored($count)->label());

    $bad = [['-1', '2'], ['1'], ['1', ''], ['x', '1'], 'x', NULL];
    foreach ($bad as $amounts) {
      $this->refused(fn () => $editor->change(['log' => $eggs->id(), 'amounts' => $amounts]));
    }
    $this->assertSame('Eggs: Farm ducks, 24 table, 0 cracked', $this->stored($eggs)->label());
  }

  /**
   * Feed can have a decimal point.
   */
  public function testChangeFeed(): void {
    $this->config('farm_waterfowl.settings')->set('feed_groups', [['flocks' => [(int) $this->ducks->id()], 'unit' => 'lb']])->save();
    $key = array_key_first(\Drupal::service(FeedGroups::class)->load());
    [$feed] = $this->save(['feed' => [$key => [['amount' => '40.5', 'type' => 'Scratch'], ['amount' => '5', 'type' => 'Waterfowl']]]]);
    \Drupal::service(RoundEditor::class)->change(['log' => $feed->id(), 'amounts' => ['38.25', '5']]);
    $this->assertSame('Feed: Farm ducks, 38.25 lb Scratch, 5 lb Waterfowl', $this->stored($feed)->label());
    $this->assertSame(38.25, (float) $this->stored($feed)->get('quantity')->referencedEntities()[0]->get('value')->decimal);
  }

  /**
   * An entry that is removed doesn't count any more, and can be put back.
   */
  public function testRemoveEntry(): void {
    $id = $this->ducks->id();
    $editor = \Drupal::service(RoundEditor::class);
    $summary = \Drupal::service(RoundSummary::class);
    $before = \Drupal::time()->getCurrentTime() - 60;
    $this->save(['timestamp' => $before, 'add' => ['bands' => 'red 1', 'breed' => 'Runner', 'flock' => $id]], BirdRecorder::class);
    $this->save(['timestamp' => $before, 'count' => [$id => '11']], BirdRecorder::class);
    [$eggs] = $this->round(['table' => '42']);
    [$banded, $unbanded] = $this->round(['problem' => ['kind' => 'died', 'band' => 'red 1', 'number' => '3']]);
    $this->assertSame(8, $this->unbanded());
    foreach ([$eggs, $banded, $unbanded] as $log) {
      $editor->change(['log' => $log->id(), 'remove' => TRUE]);
      $this->assertSame('abandoned', $this->stored($log)->get('status')->value);
    }
    $this->assertSame([], $summary->today());
    // Both kinds of birds are back.
    \Drupal::entityTypeManager()->getStorage('asset')->resetCache();
    $now = \Drupal::time()->getCurrentTime();
    $this->assertSame(['banded' => 1, 'unbanded' => 10], \Drupal::service(BirdRegister::class)->total($this->ducks, $now, $now));
    $this->assertEquals(0, Asset::load(array_column($banded->get('asset')->getValue(), 'target_id')[0])->get('archived')->value);
  }

  /**
   * Only entries of the round can be changed, by those who may change logs.
   */
  public function testChangeAccess(): void {
    $editor = \Drupal::service(RoundEditor::class);
    $other = Log::create(['type' => 'observation', 'name' => 'Mine', 'status' => 'done']);
    $other->save();
    foreach ([$other->id(), 99999, NULL, ['x']] as $log) {
      $this->refused(fn () => $editor->change(['log' => $log, 'remove' => TRUE]));
    }
    // A bird that was banded isn't an entry of the round.
    $logs = $this->save(['add' => ['bands' => 'red 1', 'breed' => 'Runner', 'flock' => $this->ducks->id()]], BirdRecorder::class);
    $this->refused(fn () => $editor->change(['log' => $logs[0]->id(), 'remove' => TRUE]));

    [$eggs] = $this->round(['table' => '42']);
    $this->setUpCurrentUser([], ['access asset collection', 'view any asset', 'view any log', 'view any quantity']);
    $this->refused(fn () => $editor->change(['log' => $eggs->id(), 'remove' => TRUE]));
    $this->assertSame('done', $this->stored($eggs)->get('status')->value);
  }

  /**
   * A number that is changed on the ordinary page changes the name too.
   */
  public function testNameFollowsNumber(): void {
    [$eggs] = $this->round(['table' => '42']);
    $edit = function (int $number) use ($eggs): LogInterface {
      $log = $this->stored($eggs);
      $quantity = $log->get('quantity')->referencedEntities()[0];
      $quantity->set('value', ['numerator' => $number, 'denominator' => 1]);
      $quantity->save();
      // The page keeps the new revision, as saving the quantity makes one.
      $log->set('quantity', [$quantity])->save();
      return $this->stored($log);
    };
    $this->assertSame('Eggs: Farm ducks, 24 table', $edit(24)->label());
    // A name that was typed is left alone.
    $log = $this->stored($eggs);
    $log->set('name', 'Best day yet')->save();
    $this->assertSame('Best day yet', $edit(25)->label());
  }

  /**
   * Deaths in one round never take off more birds than are on record.
   */
  public function testDeathsShareTheBirds(): void {
    $id = $this->ducks->id();
    $ago = \Drupal::time()->getCurrentTime() - 60;
    $this->save(['timestamp' => $ago, 'count' => [$id => '1']], BirdRecorder::class);
    [$sick] = $this->round(['problem' => ['kind' => 'sick', 'number' => '1']], ['timestamp' => $ago]);
    $logs = $this->round(['problem' => ['kind' => 'died']], ['open' => [$sick->id() => ['status' => 'died']]]);
    $this->assertSame(0, $this->unbanded());
    // One comes off, and the other is left to report.
    $names = array_map(fn ($log) => $log->label(), $logs);
    $this->assertCount(1, array_filter($names, fn ($name) => str_starts_with($name, RoundEditor::UNBANDED)), implode('; ', $names));
    $this->assertCount(1, array_filter($logs, fn ($log) => $log->get('status')->value === 'pending'));
  }

}
