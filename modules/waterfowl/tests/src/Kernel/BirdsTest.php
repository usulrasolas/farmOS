<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\BandList;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\EggBatches;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\RoundEditor;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\log\Entity\Log;
use Drupal\log\Entity\LogInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for banding, band checks, and birds that leave or move.
 *
 * Entries are made one after another in the past, because the clock doesn't
 * advance during a test.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class BirdsTest extends WaterfowlTestBase {

  /**
   * {@inheritdoc}
   */
  protected $quickFormId = 'birds';

  /**
   * The call ducks.
   */
  protected AssetInterface $calls;

  /**
   * The farm ducks.
   */
  protected AssetInterface $ducks;

  /**
   * The time of the last entry.
   */
  protected int $clock;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->calls = $this->createFlock('Call ducks');
    $this->ducks = $this->createFlock('Farm ducks');
    $this->clock = \Drupal::time()->getRequestTime() - 3600;
  }

  /**
   * Record an entry a minute after the last one.
   */
  protected function record(array $entry): array {
    $this->clock += 60;
    return \Drupal::service(BirdRecorder::class)->record($entry + [
      'id' => \Drupal::service('uuid')->generate(),
      'timestamp' => $this->clock,
    ]);
  }

  /**
   * Check that an entry is refused, and return why.
   */
  protected function refused(array $entry): string {
    $before = [Log::loadMultiple(), Asset::loadMultiple()];
    try {
      $this->record($entry);
    }
    catch (InvalidRoundException $e) {
      $this->assertSame(array_map(count(...), $before), [count(Log::loadMultiple()), count(Asset::loadMultiple())]);
      return $e->getMessage();
    }
    $this->fail('The entry should have been refused.');
  }

  /**
   * Add banded birds.
   */
  protected function add(string $bands, ?AssetInterface $flock = NULL, array $values = []): LogInterface {
    return $this->record([
      'add' => $values + ['bands' => $bands, 'breed' => 'Call duck', 'flock' => ($flock ?? $this->calls)->id()],
    ])[0];
  }

  /**
   * Hatch some call ducks and get the record of the young.
   */
  protected function hatch(int $number, int $days_ago): AssetInterface {
    $recorder = \Drupal::service(IncubationRecorder::class);
    $uuid = \Drupal::service('uuid');
    $day = fn (int $days) => (new \DateTimeImmutable("-$days days"))->format('Y-m-d');
    $logs = $recorder->record([
      'id' => $uuid->generate(),
      'set' => ['flock' => $this->calls->id(), 'breed' => 'Call duck', 'eggs' => (string) $number, 'date' => $day($days_ago + 28)],
    ]);
    $logs = $recorder->record([
      'id' => $uuid->generate(),
      'batches' => [$logs[0]->get('asset')->target_id => ['hatched' => (string) $number, 'date' => $day($days_ago)]],
    ]);
    return $logs[0]->get('asset')->referencedEntities()[1];
  }

  /**
   * Get the service that reads birds.
   */
  protected function birds(): BirdRegister {
    return \Drupal::service(BirdRegister::class);
  }

  /**
   * Get the active bird with a band.
   */
  protected function bird(string $band): ?AssetInterface {
    return $this->birds()->banded()[BandList::key($band, $this->birds()->colors())] ?? NULL;
  }

  /**
   * Get banded and unbanded birds in a flock.
   */
  protected function total(AssetInterface $flock, ?int $timestamp = NULL): array {
    return array_values($this->birds()->total($flock, $timestamp ?? $this->clock, $this->clock));
  }

  /**
   * Read some young.
   */
  protected function read(AssetInterface $young): array {
    return $this->birds()->read(Asset::load($young->id()), $this->clock);
  }

  /**
   * Get the days until the banding reminder.
   */
  protected function daysToReminder(AssetInterface $young): ?int {
    $due = $this->read($young)['due'];
    return $due === NULL ? NULL : EggBatches::days($this->clock, $due);
  }

  /**
   * Birds the farm already has are added in bulk.
   */
  public function testAdd(): void {
    $log = $this->add('1 to 3, red 5', NULL, ['sex' => 'F']);
    $this->assertSame('Added 4: Call duck, bands 1, 2, 3, Red 5', $log->label());
    $this->assertSame(['red|5', '|1', '|2', '|3'], array_map(strval(...), array_keys($this->birds()->banded())));
    $bird = $this->bird('red5');
    $this->assertSame('Call duck Red 5', $bird->label());
    $this->assertSame(['id' => 'Red 5', 'type' => 'leg_band', 'location' => ''], $bird->get('id_tag')->first()->getValue());
    $this->assertSame('F', $bird->get('sex')->value);
    $this->assertSame([4, 0], $this->total($this->calls));

    // A breed that isn't in the settings can be typed.
    $this->add('50', $this->ducks, ['other' => 'Pekin']);
    $this->assertSame('Pekin', $this->bird('50')->get('animal_type')->entity->label());

    // Bands are unique, however they are typed.
    $this->assertStringContainsString('Already on record: Call duck Red 5', $this->refused(['add' => ['bands' => '7, RED5', 'breed' => 'Runner', 'flock' => $this->ducks->id()]]));
    $this->assertStringContainsString('entered twice', $this->refused(['add' => ['bands' => '7, 7', 'breed' => 'Runner', 'flock' => $this->ducks->id()]]));
    $this->assertStringContainsString('breed', $this->refused(['add' => ['bands' => '7', 'flock' => $this->ducks->id()]]));
    $this->assertStringContainsString('flock', $this->refused(['add' => ['bands' => '7', 'breed' => 'Runner']]));
    $this->assertStringContainsString('Enter the band', $this->refused(['add' => ['breed' => 'Runner', 'flock' => $this->ducks->id()]]));
    $this->assertStringContainsString('300', $this->refused(['add' => ['bands' => '1 to 1000', 'breed' => 'Runner', 'flock' => $this->ducks->id()]]));
  }

  /**
   * A bird without a band color isn't taken for one that has a color.
   */
  public function testNumberWithoutColor(): void {
    $this->add('1', NULL, ['color' => 'Blue']);
    $this->add('1, 3', $this->ducks, ['other' => 'Goose']);
    foreach (['died', 'sold', 'missing'] as $what) {
      $this->assertStringContainsString('More than one bird has the number 1', $this->refused(['change' => ['bands' => '1', 'what' => $what]]));
    }
    // A band check looks in its own flock first.
    foreach ([[$this->calls, 'Blue 1'], [$this->ducks, 'Goose 1']] as [$flock, $name]) {
      $log = $this->record(['checks' => [$flock->id() => ['other' => '1']]])[0];
      $seen = array_map(fn ($asset) => $asset->label(), $log->get('asset')->referencedEntities());
      $this->assertStringEndsWith($name, (string) end($seen));
      $this->assertStringNotContainsString('not on the list', (string) $log->label());
    }
    // Its whole name says which one it is, and so does a number of its own.
    $this->assertSame('Died: Goose 1', $this->record(['change' => ['bands' => 'goose 1', 'what' => 'died']])[0]->label());
    $this->assertSame('Died: Goose 3', $this->record(['change' => ['bands' => '3', 'what' => 'died']])[0]->label());
    $this->assertSame('Died: Call duck Blue 1', $this->record(['change' => ['bands' => '1', 'what' => 'died']])[0]->label());
  }

  /**
   * The color and the number together make a band.
   */
  public function testColors(): void {
    $this->add('5 to 6', NULL, ['color' => 'Red']);
    $this->add('5', $this->ducks, ['color' => 'Blue', 'breed' => 'Runner']);
    $this->assertSame(['blue|5', 'red|5', 'red|6'], array_keys($this->birds()->banded()));
    foreach (['5 red', 'RED5'] as $band) {
      $this->assertStringContainsString('Already on record: Call duck Red 5', $this->refused(['add' => ['bands' => $band, 'breed' => 'Runner', 'flock' => $this->ducks->id()]]));
    }
    $this->assertStringContainsString('another color', $this->refused(['add' => ['bands' => 'blue 9', 'color' => 'Red', 'breed' => 'Runner', 'flock' => $this->ducks->id()]]));
    $this->assertStringContainsString('pick the color again', $this->refused(['add' => ['bands' => '9', 'color' => 'Mauve', 'breed' => 'Runner', 'flock' => $this->ducks->id()]]));

    // The number is enough when only one bird has it.
    $this->assertStringContainsString('More than one bird has the number 5: Runner Blue 5, Call duck Red 5', $this->refused(['change' => ['bands' => '5', 'what' => 'died']]));
    $this->assertSame('Died: Call duck Red 6', $this->record(['change' => ['bands' => '6', 'what' => 'died']])[0]->label());
    $this->assertSame('Died: Call duck Red 5', $this->record(['change' => ['bands' => '5', 'color' => 'Red', 'what' => 'died']])[0]->label());
    $this->assertSame('Band check: Farm ducks, 1 of 1 seen', $this->record(['checks' => [$this->ducks->id() => ['other' => '5']]])[0]->label());

    // A new color is added on the spot, once, and is on top of the list.
    $this->add('1', NULL, ['new_color' => 'hot  pink']);
    $this->add('2', NULL, ['new_color' => 'Hot Pink']);
    $colors = $this->config('farm_waterfowl.settings')->get('band_colors');
    $this->assertSame(['Copper', 'Hot pink'], array_slice($colors, -2));
    $this->assertSame(['Hot pink', 'Blue', 'Red'], array_slice(array_keys($this->birds()->colorOptions()), 0, 3));
    $this->assertSame('Gold (metal)', (string) $this->birds()->colorOptions()['Gold']);
    $this->assertStringContainsString('only letters', $this->refused(['add' => ['bands' => '3', 'new_color' => 'x9', 'breed' => 'Runner', 'flock' => $this->ducks->id()]]));

    // A refused entry doesn't add its color.
    $this->refused(['add' => ['bands' => '3', 'new_color' => 'Lime', 'breed' => 'Runner']]);
    $this->assertSame($colors, \Drupal::configFactory()->reset()->get('farm_waterfowl.settings')->get('band_colors'));
  }

  /**
   * Bands that were typed before there were colors are written the new way.
   */
  public function testUpdate(): void {
    $this->config('farm_waterfowl.settings')->clear('band_colors')->save();
    $this->add('red 5, 6 blue, 7');
    $this->add('5 red', $this->ducks);
    $this->config('farm_waterfowl.settings')->clear('band_colors')->save();
    $this->assertSame('Call duck red 5', $this->bird('red5')->label());

    require_once \Drupal::root() . '/' . \Drupal::service('extension.list.module')->getPath('farm_waterfowl') . '/farm_waterfowl.post_update.php';
    $message = farm_waterfowl_post_update_split_band_colors();
    $names = array_map(fn ($bird) => $bird->label(), Asset::loadMultiple(\Drupal::entityQuery('asset')->accessCheck(FALSE)->condition('type', 'animal')->sort('id')->execute()));
    $this->assertSame(['Call duck Red 5', 'Call duck Blue 6', 'Call duck 7', 'Call duck 5 red'], array_values($names));
    $this->assertSame('Blue 6', BirdRegister::band($this->bird('blue 6')));
    $this->assertStringContainsString('Call duck Red 5 and Call duck 5 red', (string) $message);
  }

  /**
   * Banding turns a head count into birds, and no bird is lost or added.
   */
  public function testBandYoung(): void {
    $young = $this->hatch(12, 70);
    $this->assertSame(12, $this->read($young)['number']);
    $logs = $this->record(['young' => [$young->id() => ['bands' => '101 to 105', 'died' => '1', 'sold' => '2']]]);
    $this->assertSame([
      "Banded 5: {$young->label()}, bands 101, 102, 103, 104, 105",
      "Died without bands: 1 of {$young->label()}",
      "Sold 2 of {$young->label()}",
    ], array_map(fn ($log) => $log->label(), $logs));
    $this->assertSame(4, $this->read($young)['number']);

    // The birds join the flock of their parents, with the same hatch date.
    $this->assertSame([5, 0], $this->total($this->calls));
    $bird = $this->bird('103');
    $this->assertSame($young->get('birthdate')->value, $bird->get('birthdate')->value);
    $this->assertSame($young->get('parent')->target_id, $bird->get('parent')->target_id);

    // The rest go to the other ducks, and then none are left.
    $this->record(['young' => [$young->id() => ['bands' => '106 to 109', 'flock' => $this->ducks->id()]]]);
    $this->assertSame([4, 0], $this->total($this->ducks));
    $this->assertTrue((bool) Asset::load($young->id())->get('archived')->value);
    $this->assertSame([], $this->birds()->young($this->clock));
    $this->assertStringContainsString('none left', $this->refused(['young' => [$young->id() => ['died' => '1']]]));
  }

  /**
   * More birds than there are can't be banded.
   */
  public function testBadYoung(): void {
    $young = $this->hatch(3, 70);
    $id = $young->id();
    $cases = [
      'which is 3' => ['bands' => '1 to 3', 'died' => '1'],
      'Enter the bands' => ['sex' => 'F'],
      'not only the date' => ['date' => date('Y-m-d', $this->clock - 86400)],
      'before they hatched' => ['died' => '1', 'date' => date('Y-m-d', $this->clock - 80 * 86400)],
      'left to move' => ['to' => 'outside', 'number' => '4'],
      'Choose where' => ['number' => '2'],
      'could not be read' => ['to' => 'moon'],
      'no longer exists' => ['to' => 'outside:9999'],
      'Only some' => ['to' => 'outside', 'number' => '2', 'answer' => 'later'],
    ];
    foreach ($cases as $message => $values) {
      $this->assertStringContainsString($message, $this->refused(['young' => [$id => $values]]));
    }
    $this->assertStringContainsString('entered twice', $this->refused([
      'young' => [$id => ['bands' => '1']],
      'add' => ['bands' => '1', 'breed' => 'Runner', 'flock' => $this->ducks->id()],
    ]));
    $this->assertStringContainsString('Nothing was entered', $this->refused(['young' => [$id => ['died' => '']]]));
  }

  /**
   * The reminder comes 9 weeks after the hatch, and a week after "Not yet".
   */
  public function testReminder(): void {
    $young = $this->hatch(6, 62);
    $this->assertSame(1, $this->daysToReminder($young));
    $this->assertFalse(BirdRegister::isDue($this->read($young), $this->clock));
    $old = $this->hatch(6, 63);
    $this->assertSame(0, $this->daysToReminder($old));
    $this->assertTrue(BirdRegister::isDue($this->read($old), $this->clock));

    // The one to ask about is on top, and is one pending task.
    $this->assertSame($old->id(), (string) array_key_first($this->birds()->young($this->clock)));
    $this->record(['young' => [$old->id() => ['answer' => 'later']]]);
    $this->assertSame(7, $this->daysToReminder($old));
    $this->record(['young' => [$old->id() => ['answer' => 'later']]]);
    $reminders = \Drupal::entityQuery('log')->accessCheck(FALSE)->condition('incubation_step', 'band')->condition('asset', $old->id())->execute();
    $this->assertCount(1, $reminders);

    // Banding some leaves the reminder for the rest, and all of them ends it.
    $this->record(['young' => [$old->id() => ['bands' => '1, 2']]]);
    $this->assertSame(7, $this->daysToReminder($old));
    $this->record(['young' => [$old->id() => ['bands' => '3 to 6']]]);
    $this->assertSame('done', Log::load(reset($reminders))->get('status')->value);
  }

  /**
   * Moving outside asks right away, unless they won't be banded.
   */
  public function testMoveOutside(): void {
    $young = $this->hatch(10, 30);
    $id = $young->id();
    $this->record(['young' => [$id => ['to' => 'brooder']]]);
    $this->assertSame('brooder', $this->read($young)['stage']);
    $this->assertSame(33, $this->daysToReminder($young));
    $this->record(['young' => [$id => ['answer' => 'later']]]);
    $this->assertSame(7, $this->daysToReminder($young));

    $logs = $this->record(['young' => [$id => ['to' => "outside:{$this->ducks->id()}"]]]);
    $this->assertSame("Moved 10 outside with Farm ducks: {$young->label()}", $logs[0]->label());
    $this->assertSame('outside', $this->read($young)['stage']);
    $this->assertSame(0, $this->daysToReminder($young));
    $this->assertSame([0, 10], $this->total($this->ducks));

    // Moving between flocks outside is not a move to the outside.
    $this->record(['young' => [$id => ['answer' => 'later']]]);
    $this->record(['young' => [$id => ['to' => "outside:{$this->calls->id()}"]]]);
    $this->assertSame(7, $this->daysToReminder($young));
    $this->assertSame([[0, 0], [0, 10]], [$this->total($this->ducks), $this->total($this->calls)]);

    // "Not banding these" ends the reminders, but they can still be banded.
    $this->record(['young' => [$id => ['answer' => 'never']]]);
    $this->assertNull($this->daysToReminder($young));
    $this->record(['young' => [$id => ['to' => 'brooder']]]);
    $this->record(['young' => [$id => ['to' => 'outside']]]);
    $this->assertNull($this->daysToReminder($young));
    $this->record(['young' => [$id => ['bands' => '1 to 10']]]);
    $this->assertSame([10, 0], $this->total($this->calls));
  }

  /**
   * If only some move outside, they get their own record and reminder.
   */
  public function testSplit(): void {
    $young = $this->hatch(10, 30);
    $logs = $this->record(['young' => [$young->id() => ['to' => "outside:{$this->calls->id()}", 'number' => '4']]]);
    $out = $logs[0]->get('asset')->entity;
    $this->assertNotSame($young->id(), $out->id());
    $this->assertSame([6, 4], [$this->read($young)['number'], $this->read($out)['number']]);
    $this->assertSame([33, 0], [$this->daysToReminder($young), $this->daysToReminder($out)]);
    $this->assertSame(['incubator', 'outside'], [$this->read($young)['stage'], $this->read($out)['stage']]);
    $this->assertSame([0, 4], $this->total($this->calls));

    // A split that stays inside keeps its date.
    $logs = $this->record(['young' => [$young->id() => ['to' => 'brooder', 'number' => '1']]]);
    $this->assertSame(33, $this->daysToReminder($logs[0]->get('asset')->entity));

    // All banded, and outside with a flock: the flock keeps the right total.
    $this->record(['young' => [$out->id() => ['bands' => '1 to 4']]]);
    $this->assertSame([4, 0], $this->total($this->calls));
  }

  /**
   * More that hatch later don't join the ones that are already outside.
   */
  public function testLaterHatch(): void {
    $day = fn (int $days) => (new \DateTimeImmutable("-$days days"))->format('Y-m-d');
    $incubation = \Drupal::service(IncubationRecorder::class);
    $id = fn () => \Drupal::service('uuid')->generate();
    $set = $incubation->record(['id' => $id(), 'set' => ['flock' => $this->calls->id(), 'breed' => 'Call duck', 'eggs' => '9', 'date' => $day(29)]]);
    $batch = $set[0]->get('asset')->target_id;
    $first = $incubation->record(['id' => $id(), 'batches' => [$batch => ['hatched' => '4', 'more' => '1', 'date' => $day(1)]]]);
    $young = $first[0]->get('asset')->referencedEntities()[1];
    $this->record(['young' => [$young->id() => ['bands' => '1', 'to' => 'outside']]]);
    $second = $incubation->record(['id' => $id(), 'batches' => [$batch => ['hatched' => '3']]]);
    $later = $second[0]->get('asset')->referencedEntities()[1];
    $this->assertNotSame($young->id(), $later->id());
    $this->assertNull(BirdRegister::band($later));
  }

  /**
   * A bird that leaves is off the record, but the past stays as it was.
   */
  public function testChange(): void {
    $this->add('1 to 5');
    $before = $this->clock;
    $logs = $this->record(['change' => ['bands' => '2', 'what' => 'died', 'note' => 'By the pond']]);
    $this->assertSame('Died: Call duck 2', $logs[0]->label());
    $this->assertSame('By the pond', $logs[0]->get('notes')->value);
    $this->record(['change' => ['bands' => '3 to 4', 'what' => 'sold']]);
    $this->assertSame([2, 0], $this->total($this->calls));
    $this->assertSame([5, 0], $this->total($this->calls, $before));
    $this->assertNull($this->bird('2'));

    $logs = $this->record(['change' => ['bands' => '1', 'what' => 'moved', 'flock' => $this->ducks->id()]]);
    $this->assertSame('Moved to Farm ducks: Call duck 1', $logs[0]->label());
    $this->assertSame([[1, 0], [1, 0]], [$this->total($this->calls), $this->total($this->ducks)]);

    // A bird that comes back, which also undoes a mistake.
    $this->record(['change' => ['bands' => '3', 'what' => 'moved', 'flock' => $this->calls->id()]]);
    $this->assertSame([2, 0], $this->total($this->calls));

    $this->assertStringContainsString('Not on record: 2, 99', $this->refused(['change' => ['bands' => '2, 99', 'what' => 'sold']]));
    $this->assertStringContainsString('Choose what', $this->refused(['change' => ['bands' => '1']]));
    $this->assertStringContainsString('Choose the flock', $this->refused(['change' => ['bands' => '1', 'what' => 'moved']]));
    $this->assertStringContainsString('before Call duck 1 was put', $this->refused(['change' => ['bands' => '1', 'what' => 'died', 'date' => date('Y-m-d', $this->clock - 86400)]]));
    $this->assertStringContainsString('entered twice', $this->refused([
      'change' => ['bands' => '1', 'what' => 'died'],
      'fate' => [$this->bird('1')->id() => 'sold'],
    ]));

    // A phone with a slow clock still changes the bird.
    $this->record(['timestamp' => $this->clock - 1800, 'change' => ['bands' => '1', 'what' => 'died']]);
    $this->assertSame([0, 0], $this->total($this->ducks));
  }

  /**
   * A check finds present, missing and unexpected birds, and edits none.
   */
  public function testCheck(): void {
    $this->add('1 to 5');
    $this->add('20', $this->ducks);
    $this->record(['change' => ['bands' => '5', 'what' => 'missing']]);
    $seen = fn (string ...$bands) => array_fill_keys(array_map(fn ($band) => $this->bird($band)->id(), $bands), '1');
    $logs = $this->record(['checks' => [$this->calls->id() => ['seen' => $seen('1', '2'), 'other' => '20, 5, 77']]]);
    $check = $logs[0];
    $this->assertSame('Band check: Call ducks, 2 of 4 seen, 3 not on the list', $check->label());
    $this->assertSame([
      'Banded birds seen' => '2 birds',
      'Banded birds not seen' => '2 birds',
      'Not on the list' => '3 birds',
    ], $this->quantities($check));
    $notes = $check->get('notes')->value;
    foreach (['Not seen: 3, 4', 'Call duck 20, on record in Farm ducks', 'Call duck 5, no longer on record', 'Not on record at all: 77'] as $note) {
      $this->assertStringContainsString($note, $notes);
    }
    $this->assertSame([[4, 0], [1, 0]], [$this->total($this->calls), $this->total($this->ducks)]);
    $missing = fn () => array_values(array_map(BirdRegister::band(...), $this->birds()->missing($this->calls, $this->birds()->lastCheck($this->calls, $this->clock), $this->clock)));
    $this->assertSame(['3', '4'], $missing());

    // Settling one leaves the other. Birds added later aren't missing.
    $this->record(['fate' => [$this->bird('3')->id() => 'died']]);
    $this->add('6');
    $this->assertSame(['4'], $missing());
    $this->assertSame([4, 0], $this->total($this->calls));

    $this->assertStringContainsString('Tick the birds', $this->refused(['checks' => [$this->calls->id() => ['unbanded' => '3']]]));
    $this->assertStringContainsString('Nothing', $this->refused(['checks' => [$this->calls->id() => ['seen' => [$this->bird('1')->id() => 0], 'other' => '']]]));
  }

  /**
   * Goose pairs are checked with the geese.
   */
  public function testCheckNested(): void {
    $geese = $this->createFlock('Geese');
    $pair = $this->createFlock('Pair 1');
    $this->assignFlock($pair, $geese);
    // Start after the pair was put with the geese.
    $this->clock = \Drupal::time()->getRequestTime() - 60;
    $this->add('1, 2', $pair);
    $this->assertSame([2, 0], $this->total($geese));
    $logs = $this->record(['checks' => [$geese->id() => ['other' => '2']]]);
    $this->assertSame('Band check: Geese, 1 of 2 seen', $logs[0]->label());
  }

  /**
   * Daily counts suggest a check and never change a bird.
   */
  public function testCountsSuggestCheck(): void {
    $count = function (int $number) {
      $this->clock += 60;
      \Drupal::service(RoundRecorder::class)->record([
        'id' => \Drupal::service('uuid')->generate(),
        'timestamp' => $this->clock,
        'flocks' => [$this->calls->id() => ['count' => (string) $number]],
      ]);
    };
    $difference = fn () => $this->birds()->difference($this->calls, $this->clock);
    // Nothing on record yet.
    $count(57);
    $this->assertNull($difference());

    $this->add('1 to 60');
    $this->record(['checks' => [$this->calls->id() => ['other' => '1 to 60']]]);
    $count(58);
    $this->assertNull($difference());
    $count(56);
    $count(57);
    $this->assertEquals(['short' => 3, 'counted' => 57, 'counts' => 3], $difference());

    // Each count is compared with what was on record at that time.
    $this->record(['change' => ['bands' => '1 to 10', 'what' => 'sold']]);
    $this->assertEquals(['short' => 3, 'counted' => 47, 'counts' => 3], $difference());
    $this->assertSame([50, 0], $this->total($this->calls));

    // After a check that finds which three are gone, their absence is no news.
    $this->record(['checks' => [$this->calls->id() => ['other' => '11 to 57']]]);
    $this->assertNull($difference());
    $count(47);
    $count(47);
    $count(47);
    $this->assertNull($difference());
  }

  /**
   * An entry that is sent again changes nothing, although the bands now exist.
   */
  public function testResend(): void {
    $entry = ['id' => self::ROUND_ID, 'add' => ['bands' => '1 to 3', 'breed' => 'Runner', 'flock' => $this->ducks->id()]];
    $this->assertCount(1, $this->record($entry));
    $this->assertSame([], $this->record($entry));
    $this->assertSame([3, 0], $this->total($this->ducks));
  }

  /**
   * A user who may not change a bird can't take it off the record.
   */
  public function testAccess(): void {
    $this->add('1');
    $this->setUpCurrentUser([], ['view any asset', 'create observation log']);
    $this->assertStringContainsString('may not change', $this->refused(['change' => ['bands' => '1', 'what' => 'died']]));
  }

  /**
   * The forms show what there is to do, and save without JavaScript.
   */
  public function testForms(): void {
    $build = fn (string $id) => \Drupal::formBuilder()->getForm(QuickForm::class, $id);
    $this->assertArrayHasKey('empty', $build('band_check'));
    $this->assertTrue($build('birds')['add']['#open']);
    $this->assertArrayNotHasKey('reminders', $build('daily_round'));

    $due = $this->hatch(6, 70);
    $later = $this->hatch(6, 20);
    $form = $build('birds');
    $card = $form['young'][$due->id()];
    $this->assertSame('Time to band them?', (string) $card['due']['#plain_text']);
    $this->assertSame('6 birds without bands · 10 weeks old · not moved yet', $card['facts']['#plain_text']);
    $this->assertSame('Call ducks', (string) $card['banded']['flock']['#empty_option']);
    $this->assertSame("young[{$later->id()}][died]", $form['later'][$later->id()]['gone']['died']['#name']);
    $this->assertCount(1, $build('daily_round')['reminders']['#items']);

    $this->submitQuickForm(['round_id' => self::ROUND_ID, 'young' => [$due->id() => ['bands' => '1 to 6']]]);
    $this->assertSame([], \Drupal::messenger()->messagesByType('error'));
    $this->clock = \Drupal::time()->getCurrentTime();
    $this->assertSame([6, 0], $this->total($this->calls));
    $this->assertFalse($build('birds')['add']['#open']);
  }

  /**
   * A phone with a slow clock can report several birds that just moved.
   */
  public function testSlowClock(): void {
    $this->add('1');
    $this->add('2');
    // The clock of this phone is behind both moves.
    $this->clock -= 600;
    [$log] = $this->record(['change' => ['bands' => '1, 2', 'what' => 'died']]);
    $this->assertCount(2, $log->get('asset'));
    $this->assertNull($this->bird('1'));
    $this->assertNull($this->bird('2'));
  }

  /**
   * Removing the death of the last young brings them back to their flock.
   */
  public function testRemoveDeathOfLastYoung(): void {
    $young = $this->hatch(3, 60);
    $this->record(['young' => [$young->id() => ['to' => "outside:{$this->ducks->id()}"]]]);
    $before = $this->birds()->young(time());
    $this->assertSame($this->ducks->id(), $before[$young->id()]['flock']?->id());
    [$death] = $this->record(['young' => [$young->id() => ['died' => '3']]]);
    $this->assertSame([], $this->birds()->young(time()));

    \Drupal::service(RoundEditor::class)->change(['log' => $death->id(), 'remove' => TRUE]);
    \Drupal::entityTypeManager()->getStorage('asset')->resetCache();
    $after = $this->birds()->young(time())[$young->id()] ?? NULL;
    $this->assertNotNull($after, 'The young are on record again.');
    $this->assertSame(3, $after['number']);
    $this->assertSame($this->ducks->id(), $after['flock']?->id());
  }

}
