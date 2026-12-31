<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\HatchReminders;
use Drupal\farm_waterfowl\Holds;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\MedicineRecorder;
use Drupal\farm_waterfowl\PurchaseRecorder;
use Drupal\farm_waterfowl\Reminders;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\log\Entity\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for what the round and the dashboard remind of.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class RemindersTest extends WaterfowlTestBase {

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
   * Get the text of some links.
   */
  protected function titles(array $links): array {
    return array_map(fn (array $link) => (string) $link['#title'], $links);
  }

  /**
   * Candling shows from the day it is due until the eggs are candled.
   */
  public function testCandling(): void {
    $set = fn (int $days) => $this->save(IncubationRecorder::class, ['set' => ['flock' => $this->ducks->id(), 'breed' => 'Runner', 'eggs' => '20', 'date' => $this->day(-$days)]])[0]->get('asset')->entity;
    $lines = fn () => \Drupal::service(HatchReminders::class)->build();
    $set(6);
    $this->assertSame([], $lines());
    $batch = $set(7);
    $this->assertSame(["Candle today: {$batch->label()}"], $this->titles($lines()));
    // The link goes to the card of that batch.
    $this->assertSame(["/quick/incubation#batch-{$batch->id()}"], array_map(fn (array $link) => $link['#url']->toString(), $lines()));
    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'incubation');
    $this->assertSame("batch-{$batch->id()}", $form['batches'][$batch->id()]['#id']);
    $late = $set(9);
    $this->assertStringStartsWith('Candling was due ', $this->titles($lines())[0]);
    $this->save(IncubationRecorder::class, ['batches' => [$late->id() => ['clear' => '2'], $batch->id() => ['clear' => '0']]]);
    $this->assertSame([], $lines());
  }

  /**
   * A dose shows each day up to the last one, and says if it was given.
   */
  public function testDoses(): void {
    $this->save(BirdRecorder::class, ['add' => ['bands' => 'red 1', 'breed' => 'Runner', 'flock' => $this->ducks->id()]], 10);
    $give = fn (array $values, int $days) => $this->save(MedicineRecorder::class, ['give' => $values + ['bands' => 'red 1', 'dose' => '1 ml twice a day']], $days)[0];
    $doses = fn () => array_map(fn (array $dose) => (string) $dose['text'], \Drupal::service(Reminders::class)->doses());
    $running = $give(['product' => 'Wormer', 'last' => $this->day(1)], 2);
    $give(['product' => 'Over', 'last' => $this->day(-1)], 3);
    $give(['product' => 'Single', 'once' => '1'], 1);
    $give(['product' => 'First today', 'last' => $this->day(2)], 0);
    $until = Holds::format($this->day(1));
    $this->assertSame([$running->id() => "Wormer, 1 ml twice a day: Runner Red 1. Last dose $until."], $doses());

    // A hold is about the days on the Medicine form, so a dose changes none.
    $holds = \Drupal::service(Holds::class)->current();
    [$dose] = $this->save(RoundRecorder::class, ['doses' => [$running->id() => '1']]);
    $this->assertSame('Dose given: Wormer, Runner Red 1', $dose->label());
    $this->assertSame('observation', $dose->bundle());
    $this->assertStringContainsString('Given today at ' . date('g:i A', (int) $dose->get('timestamp')->value), $doses()[$running->id()]);
    $this->assertEquals(array_keys($holds), array_keys(\Drupal::service(Holds::class)->current()));

    $this->expectException(InvalidRoundException::class);
    $this->save(RoundRecorder::class, ['doses' => [$dose->id() => '1']]);
  }

  /**
   * The last dose counts when the phone sends it a day later.
   */
  public function testDoseSentLate(): void {
    $medicine = $this->save(MedicineRecorder::class, ['give' => ['who' => "flock:{$this->ducks->id()}", 'product' => 'Wormer', 'last' => $this->day(-1)]], 4)[0];
    $this->assertSame([], \Drupal::service(Reminders::class)->doses());
    $round = ['doses' => [$medicine->id() => '1']];
    [$sent] = $this->save(RoundRecorder::class, $round, 1);
    $this->assertSame($this->day(-1), Holds::day((int) $sent->get('timestamp')->value));
    // The same goes for a round of today that is about yesterday.
    [$earlier] = $this->save(RoundRecorder::class, $round + ['day' => ['date' => $this->day(-1)]]);
    $this->assertSame($this->day(-1), Holds::day((int) $earlier->get('timestamp')->value));

    $this->expectException(InvalidRoundException::class);
    $this->save(RoundRecorder::class, $round);
  }

  /**
   * An answer about sick birds that is sent again isn't refused.
   */
  public function testAnswerSentAgain(): void {
    $flock = $this->ducks->id();
    $this->save(BirdRecorder::class, ['count' => [$flock => '12']], 3);
    $recorder = \Drupal::service(RoundRecorder::class);
    foreach (['better', 'died'] as $status) {
      [$report] = $this->save(RoundRecorder::class, ['flocks' => [$flock => ['problem' => ['kind' => 'sick', 'number' => '1']]]], 1);
      $round = [
        'id' => \Drupal::service('uuid')->generate(),
        'open' => [$report->id() => ['status' => $status]],
      ];
      $this->assertNotEmpty($recorder->record($round));
      $this->assertNull($recorder->question($round));
      $this->assertSame([], $recorder->record($round));

      // Another round about it is refused, and its ID stays free.
      $other = ['id' => \Drupal::service('uuid')->generate()] + $round;
      try {
        $recorder->record($other);
        $this->fail('It was saved.');
      }
      catch (InvalidRoundException) {
        $this->assertFalse($recorder->wasSaved($other['id']));
      }
    }
  }

  /**
   * A medicine without a last dose goes on until that day is entered.
   */
  public function testDoseWithoutEnd(): void {
    $medicine = $this->save(MedicineRecorder::class, ['give' => ['who' => "flock:{$this->ducks->id()}", 'product' => 'Wormer']], 2)[0];
    $doses = \Drupal::service(Reminders::class)->doses();
    $this->assertSame('Wormer: Farm ducks. No last dose entered yet.', (string) $doses[$medicine->id()]['text']);
  }

  /**
   * A sick bird stays on the round until it is better, treated or dead.
   */
  public function testSickBirds(): void {
    $id = $this->ducks->id();
    $now = \Drupal::time()->getCurrentTime();
    $this->save(BirdRecorder::class, ['add' => ['bands' => 'red 1, red 2', 'breed' => 'Runner', 'flock' => $id]], 3);
    $this->save(BirdRecorder::class, ['count' => [$id => '12']], 3);
    $sick = fn (array $values) => $this->save(RoundRecorder::class, ['flocks' => [$id => ['problem' => ['kind' => 'sick'] + $values]]], 1)[0];
    $open = fn () => array_map(fn (array $report) => (string) $report['text'], \Drupal::service(Reminders::class)->sick());
    $answer = fn ($log, string $status) => $this->save(RoundRecorder::class, ['open' => [$log->id() => ['status' => $status]]]);
    $limps = $sick(['number' => '2', 'note' => 'Limping']);
    $band = $sick(['band' => 'red 1']);
    $third = $sick([]);
    $day = date('D, M j', $now - 86400);
    $this->assertSame([
      $limps->id() => "Farm ducks, 2 birds, since $day: Limping",
      $band->id() => "Farm ducks, band red 1, since $day",
      $third->id() => "Farm ducks, since $day",
    ], $open());
    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'daily_round');
    $this->assertCount(3, array_filter(array_keys($form['care']['open']), is_int(...)));

    [$closed] = $answer($third, 'better');
    $this->assertSame([$third->id(), 'done'], [$closed->id(), $closed->get('status')->value]);
    $this->assertStringContainsString('Better', $closed->get('notes')->value);
    // The medicine has its own form, so the report stays until it is well.
    $answer($limps, 'treated');
    $this->assertStringContainsString('Treated ' . date('M j') . '.', $open()[$limps->id()]);

    // Dead birds come off record as for any other death.
    $register = \Drupal::service(BirdRegister::class);
    $this->assertSame(['banded' => 2, 'unbanded' => 10], $register->total($this->ducks, $now, $now));
    $answer($limps, 'died');
    $answer($band, 'died');
    \Drupal::entityTypeManager()->getStorage('asset')->resetCache();
    $now = \Drupal::time()->getCurrentTime();
    $this->assertSame(['banded' => 1, 'unbanded' => 8], $register->total($this->ducks, $now, $now));
    $this->assertSame([], $open());

    foreach ([[$band, 'better'], [$sick([]), 'gone']] as [$log, $status]) {
      try {
        $answer($log, $status);
        $this->fail('It should have been refused.');
      }
      catch (InvalidRoundException) {
        $this->assertNotNull(Log::load($log->id()));
      }
    }
  }

  /**
   * A drop in the eggs shows once, with both averages.
   */
  public function testEggDrop(): void {
    foreach ([40, 41, 39, 40, 41, 39, 40, 41, 39, 40, 30, 31, 32] as $back => $eggs) {
      $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['table' => (string) $eggs]]], 13 - $back);
    }
    $lines = $this->titles(\Drupal::service(Reminders::class)->build());
    $this->assertContains('Fewer eggs? Farm ducks: 31 a day in the last 3 entries, 40 a day before', $lines);
  }

  /**
   * A flock that is gathered from most days is asked about when it is blank.
   */
  public function testNoEggsYet(): void {
    $other = $this->createFlock('Call ducks');
    foreach (range(2, 6) as $back) {
      $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['table' => '20']]], $back);
    }
    $this->save(RoundRecorder::class, ['flocks' => [$other->id() => ['table' => '2']]], 5);
    $reminders = \Drupal::service(Reminders::class);
    $morning = (int) strtotime('today 9:00');
    $evening = (int) strtotime('today 18:00');
    $this->assertSame(['No eggs entered for yesterday: Farm ducks'], $this->titles($reminders->noEggs($morning)));
    $this->assertSame(['No eggs entered yet today: Farm ducks'], $this->titles($reminders->noEggs($evening)));
    // A zero that was typed is an entry.
    $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['table' => '0']]]);
    $this->assertSame([], $reminders->noEggs($evening + 6 * 3600 - 1));
  }

  /**
   * A dose counts as given, however long the names of the birds are.
   */
  public function testDoseWithLongName(): void {
    $long = $this->createFlock(str_repeat('Long flock name ', 15) . 'end');
    $this->save(MedicineRecorder::class, ['give' => ['who' => "flock:{$long->id()}", 'product' => 'A product with a name that is long too', 'last' => $this->day(1)]], 2);
    $doses = \Drupal::service(Reminders::class)->doses();
    $this->assertCount(1, $doses);
    $this->save(RoundRecorder::class, ['doses' => [array_key_first($doses) => '1']]);
    $this->assertNotNull(current(\Drupal::service(Reminders::class)->doses())['given']);
  }

  /**
   * Feed that has run out isn't enough for about 0 days.
   */
  public function testFeedRanOut(): void {
    $this->config('farm_waterfowl.settings')
      ->set('feed_groups', [['flocks' => [(int) $this->ducks->id()], 'unit' => 'lb']])
      ->save();
    $key = array_key_first(\Drupal::service(FeedGroups::class)->load());
    $this->save(PurchaseRecorder::class, ['bought' => ['feed1' => ['feed' => 'Waterfowl', 'bags' => '1', 'size' => '50', 'cost' => '20']]], 11);
    foreach (range(10, 1) as $days) {
      $this->save(RoundRecorder::class, ['feed' => [$key => [['amount' => '5', 'type' => 'Waterfowl']]]], $days);
    }
    $titles = $this->titles(\Drupal::service(Reminders::class)->build());
    $this->assertContains('Feed runs low? Waterfowl is about finished', $titles, implode('; ', $titles));
  }

}
