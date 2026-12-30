<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\Form\WaterfowlSettingsForm;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\RoundRecorder;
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
      ['flocks' => [$this->farmDucks->id(), $this->geese->id()], 'feed' => 'Layer pellets', 'unit' => 'lb'],
      ['flocks' => [$this->callDucks->id()], 'feed' => '', 'unit' => 'kg'],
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
  protected function record(array $feed, array $flocks = []): array {
    return \Drupal::service(RoundRecorder::class)->record([
      'id' => self::ROUND_ID,
      'feed' => $feed,
      'flocks' => $flocks,
    ]);
  }

  /**
   * Flocks that eat together get one log between them.
   */
  public function testSharedFeedIsOneLog(): void {
    [$shared, $calls] = $this->keys();
    $this->record([$shared => '40.5', $calls => '3']);

    $logs = $this->roundLogs();
    $this->assertCount(2, $logs);
    $this->assertSame(['input', 'done'], [$logs[0]->bundle(), $logs[0]->get('status')->value]);
    $this->assertSame('Feed: Farm ducks and Geese, 40.5 lb Layer pellets', $logs[0]->label());
    $this->assertEquals([$this->farmDucks->id(), $this->geese->id()], array_column($logs[0]->get('asset')->getValue(), 'target_id'));
    $this->assertSame(['Feed' => '40.5 lb'], $this->quantities($logs[0]));
    $quantity = $logs[0]->get('quantity')->entity;
    assert($quantity instanceof QuantityInterface);
    $this->assertSame(['material', 'weight'], [$quantity->bundle(), $quantity->get('measure')->value]);
    $this->assertSame('Layer pellets', $quantity->get('material_type')->entity->label());

    $this->assertSame('Feed: Call ducks, 3 kg', $logs[1]->label());
    $quantity = $logs[1]->get('quantity')->entity;
    assert($quantity instanceof QuantityInterface);
    $this->assertTrue($quantity->get('material_type')->isEmpty());
  }

  /**
   * Feed is separate from the egg rows, and is part of the same round.
   */
  public function testFeedAndEggsAreOneRound(): void {
    [$shared] = $this->keys();
    $feed = [$shared => '40'];
    $eggs = [$this->geese->id() => ['hatching' => '2']];
    $this->assertCount(2, $this->record($feed, $eggs));
    $this->assertCount(0, $this->record($feed, $eggs));
    $this->assertCount(2, $this->roundLogs());
  }

  /**
   * A typed zero is kept, and a blank saves nothing.
   */
  public function testZeroAndBlank(): void {
    [$shared, $calls] = $this->keys();
    $this->record([$shared => '0', $calls => ' ']);
    $this->assertCount(1, $this->roundLogs());
    $this->assertSame(['Feed' => '0 lb'], $this->quantities($this->roundLogs()[0]));
  }

  /**
   * Amounts that aren't plain numbers are refused.
   */
  #[DataProvider('badAmounts')]
  public function testBadAmounts(mixed $amount): void {
    [$shared] = $this->keys();
    $this->expectException(InvalidRoundException::class);
    $this->record([$shared => $amount]);
  }

  /**
   * Amounts that must be refused.
   */
  public static function badAmounts(): array {
    return [
      'negative' => ['-1'],
      'comma' => ['12,5'],
      'words' => ['two'],
      'two points' => ['1.2.3'],
      'only a point' => ['.'],
      'exponent' => ['1e3'],
      'too large' => ['100000'],
      'nested' => [['1']],
      'blank' => [''],
    ];
  }

  /**
   * An amount entered under old settings isn't saved under the new ones.
   */
  public function testChangedSettings(): void {
    [$shared] = $this->keys();
    $this->setFeedGroups([
      ['flocks' => [$this->farmDucks->id(), $this->geese->id()], 'feed' => 'Layer pellets', 'unit' => 'kg'],
    ]);
    $this->assertNotContains($shared, $this->keys());
    $this->expectException(InvalidRoundException::class);
    $this->expectExceptionMessage('40');
    $this->record([$shared => '40']);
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
   * The form shows one box per feeding group, or none when there are none.
   */
  public function testForm(): void {
    [$shared, $calls] = $this->keys();
    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'daily_round');
    $this->assertSame("feed[$shared]", $form['feed'][$shared]['#name']);
    $this->assertSame('Farm ducks and Geese', (string) $form['feed'][$shared]['#title']);
    $this->assertSame('lb of Layer pellets', (string) $form['feed'][$shared]['#description']);
    $this->assertSame('kg', (string) $form['feed'][$calls]['#description']);
    $this->assertCount(2, array_filter(array_keys($form['feed']), fn ($key) => !str_starts_with((string) $key, '#')));

    $this->submitQuickForm(['round_id' => self::ROUND_ID, 'feed' => [$shared => '12']]);
    $this->assertCount(1, $this->roundLogs());

    $this->setFeedGroups([]);
    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'daily_round');
    $this->assertArrayNotHasKey('feed', $form);
  }

  /**
   * The settings form adds, changes and removes groups.
   */
  public function testSettingsForm(): void {
    $row = fn (array $flocks, string $feed, string $unit) => [
      'flocks' => array_combine($flocks, $flocks),
      'feed' => $feed,
      'unit' => $unit,
    ];
    $form = \Drupal::formBuilder()->getForm(WaterfowlSettingsForm::class);
    $this->assertArrayHasKey(2, $form['feed_groups'], 'There is a blank row to add a group.');
    $this->assertArrayNotHasKey(3, $form['feed_groups']);

    $form_state = (new FormState())->setValues([
      'feed_groups' => [
        $row([(int) $this->farmDucks->id()], ' Grower ', 'bag'),
        $row([], 'Ignored', 'lb'),
        $row([(int) $this->callDucks->id(), (int) $this->geese->id()], '', 'lb'),
      ],
    ]);
    \Drupal::formBuilder()->submitForm(WaterfowlSettingsForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $this->assertEquals([
      ['flocks' => [$this->farmDucks->id()], 'feed' => 'Grower', 'unit' => 'bag'],
      ['flocks' => [$this->callDucks->id(), $this->geese->id()], 'feed' => '', 'unit' => 'lb'],
    ], $this->config('farm_waterfowl.settings')->get('feed_groups'));

    // The same flocks and feed twice would show two boxes that look alike.
    $form_state = (new FormState())->setValues([
      'feed_groups' => [
        $row([(int) $this->farmDucks->id()], 'Grower', 'lb'),
        $row([(int) $this->farmDucks->id()], 'grower', 'lb'),
      ],
    ]);
    \Drupal::formBuilder()->submitForm(WaterfowlSettingsForm::class, $form_state);
    $this->assertCount(1, $form_state->getErrors());
  }

}
