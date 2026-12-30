<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Render\Element;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\Form\WaterfowlSettingsForm;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\log\Entity\LogInterface;
use Drupal\quantity\Entity\QuantityInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for recording feed by feeding group.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class FeedTest extends WaterfowlTestBase {

  /**
   * The farm ducks, which eat with the geese.
   */
  protected AssetInterface $farmDucks;

  /**
   * The call ducks, which eat alone.
   */
  protected AssetInterface $callDucks;

  /**
   * The geese, which eat with the farm ducks.
   */
  protected AssetInterface $geese;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->farmDucks = $this->createFlock('Farm ducks');
    $this->callDucks = $this->createFlock('Call ducks');
    $this->geese = $this->createFlock('Geese');
    $this->setFeedGroups([
      ['flocks' => [$this->farmDucks->id(), $this->geese->id()], 'unit' => 'lb'],
      ['flocks' => [$this->callDucks->id()], 'unit' => 'kg'],
    ]);
  }

  /**
   * Store the feeding groups.
   */
  protected function setFeedGroups(array $groups): void {
    $this->config('farm_waterfowl.settings')->set('feed_groups', $groups)->save();
  }

  /**
   * Get the key of each feeding group, in order.
   */
  protected function keys(): array {
    return array_keys(\Drupal::service(FeedGroups::class)->load());
  }

  /**
   * Record a round.
   */
  protected function record(array $feed, array $flocks = [], string $id = self::ROUND_ID): array {
    return \Drupal::service(RoundRecorder::class)->record([
      'id' => $id,
      'feed' => $feed,
      'flocks' => $flocks,
    ]);
  }

  /**
   * Summarize a log's quantities as amount, unit, measure and feed.
   */
  protected function feeds(LogInterface $log): array {
    $summary = [];
    foreach ($log->get('quantity')->referencedEntities() as $quantity) {
      assert($quantity instanceof QuantityInterface);
      $summary[] = implode(' ', [
        $quantity->bundle(),
        $quantity->get('label')->value,
        $quantity->get('measure')->value,
        $quantity->get('value')->decimal,
        $quantity->get('units')->entity->label(),
        $quantity->get('material_type')->entity?->label() ?? '-',
      ]);
    }
    return $summary;
  }

  /**
   * The five feeds that the farm uses are there from the start.
   */
  public function testDefaultFeeds(): void {
    $this->assertSame(['Waterfowl', 'All-Flock', 'Feather-Fixer', 'Scratch', 'Fancy-Scratch'], $this->config('farm_waterfowl.settings')->get('feeds'));
  }

  /**
   * Flocks that eat together get one log, with a quantity for each feed.
   */
  public function testSharedFeedIsOneLog(): void {
    [$shared, $calls] = $this->keys();
    $this->record([
      $shared => [
        ['amount' => '40.5', 'type' => 'Waterfowl'],
        ['amount' => '5', 'type' => 'Fancy-Scratch'],
      ],
      $calls => [['amount' => '3', 'type' => 'All-Flock']],
    ]);

    $logs = $this->roundLogs();
    $this->assertCount(2, $logs);
    $this->assertSame(['input', 'done'], [$logs[0]->bundle(), $logs[0]->get('status')->value]);
    $this->assertSame('Feed: Farm ducks and Geese, 40.5 lb Waterfowl, 5 lb Fancy-Scratch', $logs[0]->label());
    $this->assertEquals([$this->farmDucks->id(), $this->geese->id()], array_column($logs[0]->get('asset')->getValue(), 'target_id'));
    $this->assertSame([
      'material Feed weight 40.5 lb Waterfowl',
      'material Feed weight 5 lb Fancy-Scratch',
    ], $this->feeds($logs[0]));
    $this->assertSame('Feed: Call ducks, 3 kg All-Flock', $logs[1]->label());
  }

  /**
   * Feed is separate from the egg rows, and is part of the same round.
   */
  public function testFeedAndEggsAreOneRound(): void {
    [$shared] = $this->keys();
    $feed = [$shared => [['amount' => '40', 'type' => 'Scratch']]];
    $eggs = [$this->geese->id() => ['hatching' => '2']];
    $this->assertCount(2, $this->record($feed, $eggs));
    $this->assertCount(0, $this->record($feed, $eggs));
    $this->assertCount(2, $this->roundLogs());
  }

  /**
   * A typed zero is kept. A feed picked without an amount saves nothing.
   */
  public function testZeroAndBlank(): void {
    [$shared, $calls] = $this->keys();
    $this->record([
      $shared => [['amount' => '0', 'type' => 'Scratch'], ['amount' => ' ', 'type' => 'Waterfowl']],
      $calls => [['amount' => '', 'type' => 'All-Flock']],
    ]);
    $this->assertCount(1, $this->roundLogs());
    $this->assertSame(['material Feed weight 0 lb Scratch'], $this->feeds($this->roundLogs()[0]));
  }

  /**
   * Anything that isn't a plain amount of a listed feed is refused.
   */
  #[DataProvider('badFeeds')]
  public function testBadFeeds(mixed $feed): void {
    [$shared] = $this->keys();
    $this->expectException(InvalidRoundException::class);
    $this->record([$shared => $feed]);
  }

  /**
   * Feeds that must be refused.
   */
  public static function badFeeds(): array {
    $amount = fn (mixed $amount) => [[['amount' => $amount, 'type' => 'Scratch']]];
    return [
      'negative' => $amount('-1'),
      'comma' => $amount('12,5'),
      'words' => $amount('two'),
      'two points' => $amount('1.2.3'),
      'only a point' => $amount('.'),
      'exponent' => $amount('1e3'),
      'too large' => $amount('100000'),
      'nested' => $amount(['1']),
      'blank' => $amount(''),
      'no feed picked' => [[['amount' => '1', 'type' => '']]],
      'nested feed' => [[['amount' => '1', 'type' => ['Scratch']]]],
    ];
  }

  /**
   * An amount entered under old settings isn't saved under the new ones.
   */
  public function testChangedSettings(): void {
    [$shared] = $this->keys();
    $feed = [$shared => [['amount' => '40', 'type' => 'Scratch']]];
    $refused = function (array $feed, string $text): void {
      try {
        $this->record($feed);
        $this->fail('The round should have been refused.');
      }
      catch (InvalidRoundException $e) {
        $this->assertStringContainsString($text, $e->getMessage());
      }
    };

    // The feed was taken off the list.
    $this->config('farm_waterfowl.settings')->set('feeds', ['Waterfowl'])->save();
    $refused($feed, 'again: 40 Scratch');

    // The unit changed.
    $this->setFeedGroups([['flocks' => [$this->farmDucks->id(), $this->geese->id()], 'unit' => 'kg']]);
    $this->assertNotContains($shared, $this->keys());
    $refused($feed, 'again: 40 Scratch');

    // The amount came from a page that had one feed per group.
    $refused(['5a696473b90c' => '40'], 'again: 40');
    $this->assertCount(0, $this->roundLogs());
  }

  /**
   * Each group remembers the feed it had last, separately for a second feed.
   */
  public function testLastFeedIsRemembered(): void {
    [$shared, $calls] = $this->keys();
    $last = fn () => array_column(\Drupal::service(FeedGroups::class)->load(), 'last', NULL);
    $this->assertSame([[], []], $last());

    $this->record([$shared => [['amount' => '40', 'type' => 'Waterfowl'], ['amount' => '5', 'type' => 'Scratch']]]);
    $this->assertSame([['Waterfowl', 'Scratch'], []], $last());

    // A day without the second feed doesn't forget it.
    $this->record([
      $shared => [['amount' => '40', 'type' => 'All-Flock']],
      $calls => [['amount' => '3', 'type' => 'Feather-Fixer']],
    ], [], '0b9f3a52-6d0e-4b0c-9a51-6c1c5f0f7a02');
    $this->assertSame([['All-Flock', 'Scratch'], ['Feather-Fixer']], $last());

    // A feed that is off the list isn't offered.
    $this->config('farm_waterfowl.settings')->set('feeds', ['All-Flock'])->save();
    $this->assertSame([['All-Flock', ''], ['']], $last());
  }

  /**
   * Archived flocks drop out of their group, and an empty group is hidden.
   */
  public function testArchivedFlocks(): void {
    $this->geese->set('archived', TRUE)->save();
    $this->callDucks->set('archived', TRUE)->save();
    $groups = \Drupal::service(FeedGroups::class)->load();
    $this->assertSame(['Farm ducks'], array_column($groups, 'name'));
  }

  /**
   * Feed boxes show only to users who may record feed.
   */
  public function testAccess(): void {
    $this->assertCount(2, $this->keys());
    $this->setUpCurrentUser([], ['view any asset', 'create harvest log', 'create observation log']);
    $this->assertSame([], $this->keys());
  }

  /**
   * Each feeding group has an amount and a feed, with room for a second feed.
   */
  public function testForm(): void {
    [$shared, $calls] = $this->keys();
    $build = fn () => \Drupal::formBuilder()->getForm(QuickForm::class, 'daily_round');
    $form = $build();
    $group = $form['feed'][$shared];
    $this->assertSame('Farm ducks and Geese', (string) $group['#title']);
    $this->assertSame("feed[$shared][0][amount]", $group['first']['amount']['#name']);
    $this->assertSame('Amount, lb', (string) $group['first']['amount']['#title']);
    $this->assertSame('Amount, kg', (string) $form['feed'][$calls]['first']['amount']['#title']);
    $this->assertSame(['', 'Waterfowl', 'All-Flock', 'Feather-Fixer', 'Scratch', 'Fancy-Scratch'], array_keys($group['first']['type']['#options']));
    $this->assertSame('', $group['first']['type']['#value'], 'No feed is assumed the first time.');
    $this->assertFalse($group['more']['#open']);

    $this->submitQuickForm([
      'round_id' => self::ROUND_ID,
      'feed' => [$shared => [['amount' => '12', 'type' => 'Waterfowl'], ['amount' => '2', 'type' => 'Scratch']]],
    ]);
    $this->assertCount(1, $this->roundLogs());

    // The next round starts from the feeds used last.
    $form = $build();
    $group = $form['feed'][$shared];
    $this->assertSame('Waterfowl', $group['first']['type']['#value']);
    $this->assertSame('Scratch', $group['more']['second']['type']['#value']);
    $this->assertTrue($group['more']['#open']);
    $this->assertFalse($form['feed'][$calls]['more']['#open']);

    // Without a group the card stays, and says where to add one.
    $this->setFeedGroups([]);
    $feed = $build()['feed'];
    $this->assertSame(['empty'], Element::children($feed));
    $this->assertStringContainsString('/farm/settings/waterfowl', (string) $feed['empty']['#markup']);
  }

  /**
   * The settings form keeps the list of feeds, and adds and removes groups.
   */
  public function testSettingsForm(): void {
    $row = fn (array $flocks, string $unit) => ['flocks' => array_combine($flocks, $flocks), 'unit' => $unit];
    [$farm, $call, $geese] = array_map(fn ($flock) => (int) $flock->id(), [$this->farmDucks, $this->callDucks, $this->geese]);
    $form = \Drupal::formBuilder()->getForm(WaterfowlSettingsForm::class);
    $this->assertSame("Waterfowl\nAll-Flock\nFeather-Fixer\nScratch\nFancy-Scratch", $form['feeds']['#default_value']);
    $this->assertArrayHasKey(2, $form['feed_groups'], 'There is a blank row to add a group.');
    $this->assertArrayNotHasKey(3, $form['feed_groups']);

    $form_state = (new FormState())->setValues([
      'feeds' => " Waterfowl \r\n\r\nCorn\r\nwaterfowl\r\n",
      'feed_groups' => [$row([$farm], 'bag'), $row([], 'lb'), $row([$call, $geese], 'lb')],
    ]);
    \Drupal::formBuilder()->submitForm(WaterfowlSettingsForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $config = $this->config('farm_waterfowl.settings');
    $this->assertSame(['Waterfowl', 'Corn'], $config->get('feeds'));
    $this->assertEquals([
      ['flocks' => [$farm], 'unit' => 'bag'],
      ['flocks' => [$call, $geese], 'unit' => 'lb'],
    ], $config->get('feed_groups'));

    // Two boxes for the same flocks would look alike.
    $form_state = (new FormState())->setValues([
      'feeds' => 'Corn',
      'feed_groups' => [$row([$farm], 'lb'), $row([$farm], 'bag')],
    ]);
    \Drupal::formBuilder()->submitForm(WaterfowlSettingsForm::class, $form_state);
    $this->assertCount(1, $form_state->getErrors());
  }

  /**
   * The update keeps the feed that each group had when it had only one.
   */
  public function testUpdate(): void {
    require_once dirname(__DIR__, 3) . '/farm_waterfowl.post_update.php';
    \Drupal::service('config.storage')->write('farm_waterfowl.settings', [
      'feed_groups' => [
        ['flocks' => [(int) $this->farmDucks->id()], 'feed' => 'Corn', 'unit' => 'lb'],
        ['flocks' => [(int) $this->farmDucks->id()], 'feed' => 'scratch', 'unit' => 'lb'],
        ['flocks' => [(int) $this->callDucks->id()], 'feed' => '', 'unit' => 'kg'],
      ],
    ]);
    \Drupal::configFactory()->reset();
    farm_waterfowl_post_update_feed_list();
    $config = $this->config('farm_waterfowl.settings');
    $this->assertSame(['Waterfowl', 'All-Flock', 'Feather-Fixer', 'Scratch', 'Fancy-Scratch', 'Corn'], $config->get('feeds'));
    $this->assertEquals([
      ['flocks' => [$this->farmDucks->id()], 'unit' => 'lb'],
      ['flocks' => [$this->callDucks->id()], 'unit' => 'kg'],
    ], $config->get('feed_groups'));

    // Running it again changes nothing.
    $config->set('feeds', ['Corn'])->save();
    farm_waterfowl_post_update_feed_list();
    $this->assertSame(['Corn'], $this->config('farm_waterfowl.settings')->get('feeds'));
  }

}
