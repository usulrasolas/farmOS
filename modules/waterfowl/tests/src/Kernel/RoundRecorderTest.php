<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\FlockReports;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\quantity\Entity\QuantityInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for saving a daily round.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class RoundRecorderTest extends WaterfowlTestBase {

  /**
   * Record a round for one flock.
   */
  protected function record(array $flocks, array $round = []): array {
    return \Drupal::service(RoundRecorder::class)->record($round + [
      'id' => self::ROUND_ID,
      'flocks' => $flocks,
    ]);
  }

  /**
   * Each egg grade is a separate quantity on one harvest log per flock.
   */
  public function testEggsAreSavedByGrade(): void {
    $flock = $this->createFlock('Call ducks');
    $pen = $this->createPen('Call pen');
    $this->moveFlock($flock, $pen);
    $this->record([$flock->id() => ['table' => '12', 'hatching' => '3', 'cracked' => '1']]);

    $logs = $this->roundLogs();
    $this->assertCount(1, $logs);
    $this->assertEquals('harvest', $logs[0]->bundle());
    $this->assertEquals('done', $logs[0]->get('status')->value);
    $this->assertEquals('Eggs: Call ducks, 12 table, 3 hatching, 1 cracked', $logs[0]->label());
    $this->assertEquals([$flock->id()], array_column($logs[0]->get('asset')->getValue(), 'target_id'));
    $this->assertEquals([$pen->id()], array_column($logs[0]->get('location')->getValue(), 'target_id'));
    $this->assertEquals([
      'Table eggs' => '12 eggs',
      'Hatching eggs' => '3 eggs',
      'Cracked eggs' => '1 eggs',
    ], $this->quantities($logs[0]));
  }

  /**
   * A typed zero is a real observation, and a blank is not recorded.
   */
  public function testZeroIsKeptAndBlankIsNot(): void {
    $flock = $this->createFlock('Farm ducks');
    $quiet = $this->createFlock('Call ducks');
    $this->record([
      $flock->id() => ['table' => '0', 'hatching' => '', 'cracked' => NULL],
      $quiet->id() => ['table' => '', 'count' => ''],
    ]);

    $logs = $this->roundLogs();
    $this->assertCount(1, $logs);
    $this->assertEquals(['Table eggs' => '0 eggs'], $this->quantities($logs[0]));
  }

  /**
   * The bird count is an estimate that never touches inventory.
   */
  public function testCountIsAnEstimate(): void {
    $flock = $this->createFlock('Farm ducks');
    $this->record([$flock->id() => ['count' => '64']]);

    $logs = $this->roundLogs();
    $this->assertCount(1, $logs);
    $this->assertEquals('observation', $logs[0]->bundle());
    $this->assertEquals('done', $logs[0]->get('status')->value);
    $this->assertEquals('Estimated count: Farm ducks, about 64', $logs[0]->label());
    $this->assertEquals(['Estimated birds' => '64 birds'], $this->quantities($logs[0]));
    $quantity = $logs[0]->get('quantity')->entity;
    assert($quantity instanceof QuantityInterface);
    $this->assertTrue($quantity->get('inventory_adjustment')->isEmpty());
  }

  /**
   * A problem stays open and flagged until somebody deals with it.
   */
  public function testProblemStaysOpen(): void {
    $flock = $this->createFlock('Farm ducks');
    $this->record([
      $flock->id() => [
        'problem' => ['kind' => 'died', 'number' => '2', 'band' => 'A17', 'note' => 'By the pond'],
      ],
    ]);

    $logs = $this->roundLogs();
    $this->assertCount(1, $logs);
    $this->assertEquals('observation', $logs[0]->bundle());
    $this->assertEquals('pending', $logs[0]->get('status')->value);
    $this->assertEquals('priority', $logs[0]->get('flag')->value);
    $this->assertEquals('Died: Farm ducks, band A17', $logs[0]->label());
    $this->assertEquals(['Birds died' => '2 birds'], $this->quantities($logs[0]));
    $this->assertEquals("Band: A17\n\nBy the pond", $logs[0]->get('notes')->value);
  }

  /**
   * A bird that died is taken off record by its band.
   */
  public function testDeathByBand(): void {
    $ducks = $this->createFlock('Farm ducks');
    $calls = $this->createFlock('Call ducks');
    $add = fn (string $bands, string $color, int $flock) => \Drupal::service(BirdRecorder::class)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'timestamp' => \Drupal::time()->getCurrentTime() - 86400,
      'add' => ['bands' => $bands, 'color' => $color, 'breed' => 'Runner', 'flock' => $flock],
    ]);
    $add('1 to 5', 'Red', (int) $ducks->id());
    $add('1 to 3', 'Blue', (int) $calls->id());
    $register = \Drupal::service(BirdRegister::class);
    // Read the clock each time, because a save can fall in the next second.
    $now = fn () => \Drupal::time()->getCurrentTime();
    $left = fn () => [$register->total($ducks, $now(), $now())['banded'], $register->total($calls, $now(), $now())['banded']];
    $died = function (string $band, string $number = '', array $more = []) use ($ducks) {
      $problem = ['kind' => 'died', 'band' => $band, 'number' => $number, 'note' => 'By the pond'];
      return $this->record([$ducks->id() => ['problem' => $problem]] + $more, ['id' => \Drupal::service('uuid')->generate()]);
    };
    $names = fn (array $logs) => array_map(fn ($log) => $log->get('status')->value . ' ' . $log->label(), $logs);

    // Red 1 and Blue 1 exist, and the one in this flock is meant.
    $logs = $died('1', '1');
    $this->assertSame(['done Died: Runner Red 1'], $names($logs));
    $this->assertSame('By the pond', $logs[0]->get('notes')->value);
    $this->assertSame([4, 3], $left());
    $this->assertSame(['died' => 1, 'missing' => 0], \Drupal::service(FlockReports::class)->losses($now() - 86400, $now()));
    $this->assertSame(0, \Drupal::service(FlockReports::class)->openDeaths());

    // 3 died, 1 is found by its band, and 2 are left to report.
    $logs = $died('red 2, A17', '3');
    $this->assertSame(['done Died: Runner Red 2', 'pending Died: Farm ducks, band A17'], $names($logs));
    $this->assertSame(['Birds died' => '2 birds'], $this->quantities($logs[1]));
    $this->assertSame([3, 3], $left());

    // It is off record already, so it is only reported.
    $this->assertSame(['pending Died: Farm ducks, band red 2'], $names($died('red 2')));

    // Nothing is saved when an entry doesn't add up.
    $twice = [$calls->id() => ['problem' => ['kind' => 'died', 'band' => 'red 3']]];
    foreach ([['red 3, red 4', '1'], ['red 3', '', $twice]] as $entry) {
      try {
        $died(...$entry);
        $this->fail('The round should have been refused.');
      }
      catch (InvalidRoundException) {
        $this->assertSame([3, 3], $left());
      }
    }

    // A sick bird stays on record.
    $this->record([$ducks->id() => ['problem' => ['kind' => 'sick', 'band' => 'red 3']]]);
    // Asked again on purpose, as the records changed in between.
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertSame([3, 3], $left());

    // Without the right to change birds, a death is still reported.
    $this->setUpCurrentUser([], ['view any group asset', 'view any animal asset', 'create observation log', 'create harvest log', 'access asset collection', 'use text format default']);
    $this->assertSame(['pending Died: Farm ducks, band red 3'], $names($died('red 3')));
    $this->assertSame([3, 3], $left());
  }

  /**
   * A number without a color never takes a bird of another flock off record.
   */
  public function testDeathByNumber(): void {
    $flocks = [];
    foreach (['ducks', 'calls', 'geese'] as $name) {
      $flocks[$name] = $this->createFlock($name);
    }
    $add = fn (string $bands, ?string $color, string $breed, string $flock) => \Drupal::service(BirdRecorder::class)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'timestamp' => \Drupal::time()->getCurrentTime() - 86400,
      'add' => ['bands' => $bands, 'color' => $color, 'other' => $breed, 'flock' => $flocks[$flock]->id()],
    ]);
    $add('1 to 9', 'Red', 'Runner', 'ducks');
    $add('1 to 4', 'Blue', 'Call duck', 'calls');
    $add('4', 'Green', 'Call duck', 'calls');
    $add('1 to 3', NULL, 'Goose', 'geese');
    $add('2', 'Green', 'Goose', 'geese');
    foreach ([
      ['calls', '1', 'done Died: Call duck Blue 1'],
      ['calls', '3', 'done Died: Call duck Blue 3'],
      // Only a farm duck has it.
      ['geese', '9', 'pending Died: geese, band 9'],
      // Two birds in the flock fit, with two colors, or with and without one.
      ['calls', '4', 'pending Died: calls, band 4'],
      ['geese', '2', 'pending Died: geese, band 2'],
      // The number of its own flock, and then none is left there.
      ['geese', '1', 'done Died: Goose 1'],
      ['geese', '1', 'pending Died: geese, band 1'],
      ['geese', 'goose 2', 'done Died: Goose 2'],
      // Color and number point to one bird, wherever it is.
      ['calls', 'red 9', 'done Died: Runner Red 9'],
    ] as [$flock, $band, $expected]) {
      $logs = $this->record([$flocks[$flock]->id() => ['problem' => ['kind' => 'died', 'band' => $band]]], ['id' => \Drupal::service('uuid')->generate()]);
      $this->assertSame([$expected], array_map(fn ($log) => $log->get('status')->value . ' ' . $log->label(), $logs), "$flock $band");
    }
    $this->assertCount(18 - 5, \Drupal::service(BirdRegister::class)->banded());
  }

  /**
   * Details typed without choosing a kind of problem are not lost.
   */
  public function testProblemNoteWithoutKind(): void {
    $flock = $this->createFlock('Farm ducks');
    $this->record([$flock->id() => ['problem' => ['kind' => '', 'note' => 'Fence down']]]);

    $logs = $this->roundLogs();
    $this->assertCount(1, $logs);
    $this->assertEquals('Other problem: Farm ducks', $logs[0]->label());
    $this->assertEquals('Fence down', $logs[0]->get('notes')->value);
  }

  /**
   * Sending the same round twice saves it once.
   */
  public function testResendDoesNotDuplicate(): void {
    $flock = $this->createFlock('Farm ducks');
    $this->assertCount(1, $this->record([$flock->id() => ['table' => '5']]));
    $this->assertCount(0, $this->record([$flock->id() => ['table' => '5']]));
    $this->assertCount(1, $this->roundLogs());
  }

  /**
   * A failure part way leaves nothing behind, so a resend is safe.
   */
  public function testFailureSavesNothing(): void {
    $flock = $this->createFlock('Farm ducks');
    \Drupal::state()->set('farm_waterfowl_test.fail', TRUE);
    $this->enableModules(['farm_waterfowl_test']);
    try {
      $this->record([$flock->id() => ['table' => '5', 'count' => '60']]);
      $this->fail('The save should have failed.');
    }
    catch (EntityStorageException) {
      $this->assertCount(0, $this->roundLogs());
    }
    \Drupal::state()->set('farm_waterfowl_test.fail', FALSE);
    $this->assertCount(2, $this->record([$flock->id() => ['table' => '5', 'count' => '60']]));
  }

  /**
   * A late send keeps the time of the round, and is never in the future.
   */
  public function testTimestamp(): void {
    $flock = $this->createFlock('Farm ducks');
    $now = \Drupal::time()->getCurrentTime();
    $this->record([$flock->id() => ['table' => '5']], ['timestamp' => $now - 7200]);
    $this->record([$flock->id() => ['table' => '5']], [
      'id' => '0b9f3a52-6d0e-4b0c-9a51-6c1c5f0f7a02',
      'timestamp' => $now + 86400,
    ]);
    $logs = $this->roundLogs();
    $this->assertEquals($now - 7200, $logs[0]->get('timestamp')->value);
    $this->assertLessThanOrEqual(\Drupal::time()->getCurrentTime(), (int) $logs[1]->get('timestamp')->value);
    $this->assertGreaterThanOrEqual($now, (int) $logs[1]->get('timestamp')->value);
  }

  /**
   * Bad input is refused as a whole, with nothing saved.
   */
  #[DataProvider('badValues')]
  public function testBadValuesAreRefused(array $values): void {
    $flock = $this->createFlock('Farm ducks');
    try {
      $this->record([$flock->id() => $values]);
      $this->fail('The round should have been refused.');
    }
    catch (InvalidRoundException) {
      $this->assertCount(0, $this->roundLogs());
    }
    $this->assertCount(1, $this->record([$flock->id() => ['table' => '5']]));
  }

  /**
   * Values that must be refused.
   */
  public static function badValues(): array {
    return [
      'nothing entered' => [['table' => '', 'count' => '']],
      'negative' => [['table' => '5', 'count' => '-1']],
      'fraction' => [['table' => '1.5']],
      'words' => [['table' => 'five']],
      'too large' => [['table' => '1000000']],
      'nested value' => [['table' => ['5']]],
      'unknown problem' => [['problem' => ['kind' => 'eaten']]],
      'nested problem note' => [['problem' => ['kind' => 'died', 'note' => ['x']]]],
    ];
  }

  /**
   * Messages are plain text, so that a phone can show them as they are.
   */
  public function testMessageIsPlainText(): void {
    $flock = $this->createFlock("Kim's Runners & Rouens");
    $this->expectExceptionMessage("Table eggs for Kim's Runners & Rouens must be a whole number");
    $this->record([$flock->id() => ['table' => 'x']]);
  }

  /**
   * A round needs a proper ID and flocks that exist and may be seen.
   */
  public function testBadRoundsAreRefused(): void {
    $flock = $this->createFlock('Farm ducks');
    $pen = $this->createPen('Pen');
    $rounds = [
      'bad id' => [[$flock->id() => ['table' => '5']], ['id' => 'nope']],
      'missing flock' => [[999 => ['table' => '5']], []],
      'not a flock' => [[$pen->id() => ['table' => '5']], []],
    ];
    foreach ($rounds as $case => [$flocks, $round]) {
      try {
        $this->record($flocks, $round);
        $this->fail("Should have been refused: $case");
      }
      catch (InvalidRoundException) {
        $this->assertCount(0, $this->roundLogs(), $case);
      }
    }
    $this->setUpCurrentUser([], ['create harvest log', 'create observation log']);
    $this->expectException(InvalidRoundException::class);
    $this->record([$flock->id() => ['table' => '5']]);
  }

}
