<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Core\Render\Element;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\Controller\HatchController;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\Form\WaterfowlSettingsForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for the flocks form, and for what a new site shows.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class FlocksTest extends WaterfowlTestBase {

  /**
   * {@inheritdoc}
   */
  protected $quickFormId = 'flocks';

  /**
   * Get the flocks as names, with the names of the flocks inside each.
   */
  protected function flocks(): array {
    $flocks = [];
    foreach (\Drupal::service(FlockList::class)->load() as ['flock' => $flock, 'members' => $members]) {
      $flocks[$flock->label()] = array_map(fn ($member) => $member->label(), $members);
    }
    return $flocks;
  }

  /**
   * Render a form to HTML.
   */
  protected function html(string $class, string ...$args): string {
    $form = \Drupal::formBuilder()->getForm($class, ...$args);
    return (string) \Drupal::service('renderer')->renderInIsolation($form);
  }

  /**
   * Several flocks are added at once, and pairs go inside one.
   */
  public function testAdd(): void {
    $this->submitQuickForm(['names' => "Farm ducks\r\n\r\n  Geese  "]);
    $this->assertSame([], \Drupal::messenger()->messagesByType('error'));
    $this->assertSame(['Farm ducks' => [], 'Geese' => []], $this->flocks());

    $geese = \Drupal::service(FlockList::class)->load()[1]['flock'];
    $this->submitQuickForm(['names' => "Pair 1\nPair 2", 'inside' => $geese->id()]);
    $this->assertSame(['Farm ducks' => [], 'Geese' => ['Pair 1', 'Pair 2']], $this->flocks());
  }

  /**
   * A name can be used once, also among pairs, and nothing is half saved.
   */
  public function testRefused(): void {
    $geese = $this->createFlock('Geese');
    $this->assignFlock($this->createFlock('Pair 1'), $geese);
    foreach (["New\ngeese", "New\npair 1", "Same\nsame", str_repeat('a', 101), " \n "] as $names) {
      $this->submitQuickForm(['names' => $names]);
      $this->assertNotEmpty(\Drupal::messenger()->messagesByType('error'), $names);
      \Drupal::messenger()->deleteAll();
      $this->assertSame(['Geese' => ['Pair 1']], $this->flocks());
    }
  }

  /**
   * The number of birds is set with or without adding a flock.
   */
  public function testNumber(): void {
    $ducks = $this->createFlock('Farm ducks');
    $this->submitQuickForm(['count' => [$ducks->id() => '52'], 'names' => 'Geese']);
    $this->assertSame([], \Drupal::messenger()->messagesByType('error'));
    $this->assertSame(['Farm ducks' => [], 'Geese' => []], $this->flocks());
    $this->submitQuickForm(['count' => [$ducks->id() => '50'], 'names' => '']);
    $this->assertSame([], \Drupal::messenger()->messagesByType('error'));
    $now = \Drupal::time()->getCurrentTime();
    $this->assertSame(['banded' => 0, 'unbanded' => 50], \Drupal::service(BirdRegister::class)->total($ducks, $now, $now));
    $this->submitQuickForm(['count' => [$ducks->id() => 'many'], 'names' => '']);
    $this->assertNotEmpty(\Drupal::messenger()->messagesByType('error'));
  }

  /**
   * The dashboard links to every form that the user may use.
   */
  public function testDashboardLinks(): void {
    \Drupal::service('router.builder')->rebuild();
    $panes = \Drupal::moduleHandler()->invokeAll('farm_dashboard_panes');
    $links = function () use ($panes) {
      $build = \Drupal::service('plugin.manager.block')->createInstance($panes['waterfowl_links']['block'])->build();
      return Element::children($build);
    };
    $all = ['daily-round', 'sales', 'purchases', 'incubation', 'birds', 'move', 'band-check', 'medicine', 'flocks', 'reports', 'hatches'];
    $this->assertSame(['band', ...$all, 'everything'], $links());
    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertSame([], $links());
  }

  /**
   * On a new site, no part of a form is missing without a word.
   */
  public function testNewSite(): void {
    foreach (['daily_round', 'incubation', 'birds', 'medicine', 'move'] as $id) {
      $this->assertStringContainsString("/quick/flocks?destination=/quick/$id", $this->html(QuickForm::class, $id), $id);
    }
    $this->assertStringContainsString('/quick/flocks', $this->html(WaterfowlSettingsForm::class));
    $results = HatchController::create($this->container)->results();
    $this->assertStringContainsString('/quick/incubation', (string) $results['empty']['#markup']);

    $this->createFlock('Farm ducks');
    $this->assertStringContainsString('which flocks eat together', $this->html(QuickForm::class, 'daily_round'));
    $this->assertStringContainsString('No banded birds are on record yet', $this->html(QuickForm::class, 'birds'));
    $medicine = $this->html(QuickForm::class, 'medicine');
    $this->assertStringContainsString('No banded birds are on record yet', $medicine);
    $this->assertStringContainsString('Farm ducks', $medicine);
  }

}
