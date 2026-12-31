<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Render\Element;
use Drupal\Core\Site\Settings;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\BackupCheck;
use Drupal\farm_waterfowl\Reminders;
use Drupal\farm_waterfowl\SaleRecorder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the links and warnings on the dashboard, and names used before.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class DashboardTest extends WaterfowlTestBase {

  /**
   * Set the file with the time of the last good backup.
   */
  protected function setBackup(?string $content): void {
    $file = $this->siteDirectory . '/restic-last-ok';
    @unlink($file);
    if ($content !== NULL) {
      file_put_contents($file, $content);
    }
    new Settings([BackupCheck::SETTING => $file] + Settings::getAll());
  }

  /**
   * Get the warnings about the backup on the dashboard.
   */
  protected function warnings(): array {
    $lines = array_map(fn (array $line) => (string) ($line['#title'] ?? $line['#markup']), \Drupal::service(Reminders::class)->build(FALSE));
    return array_values(preg_grep('/backup/', $lines));
  }

  /**
   * A backup that is older than a day and a half is named, and a new one isn't.
   */
  public function testBackup(): void {
    $now = \Drupal::time()->getCurrentTime();
    // A site that doesn't say where the file is has nothing to check.
    $this->assertSame([], $this->warnings());
    $this->setBackup($now - 35 * 3600 . "\n");
    $this->assertSame([], $this->warnings());
    $old = $now - 37 * 3600;
    $this->setBackup("$old\n");
    $this->assertSame(['No good backup since ' . date('D, M j, g:i A', $old) . '. Look at the backup on the farm’s computer.'], $this->warnings());
    // It isn't about today's round.
    $this->assertStringNotContainsString('backup', print_r(array_map(fn (array $line) => (string) ($line['#title'] ?? $line['#markup']), \Drupal::service(Reminders::class)->build()), TRUE));
    // No answer isn't a good answer.
    foreach ([NULL, '', 'failed'] as $content) {
      $this->setBackup($content);
      $this->assertSame(['It isn’t known when the last good backup was. Look at the backup on the farm’s computer.'], $this->warnings());
    }
  }

  /**
   * The daily round comes first, and what is used rarely is folded away.
   */
  public function testLinks(): void {
    $this->createFlock('Farm ducks');
    \Drupal::service('router.builder')->rebuild();
    $block = \Drupal::service('plugin.manager.block')->createInstance('farm_waterfowl_links')->build();
    $keys = Element::children($block);
    $this->assertSame('daily-round', $keys[0]);
    $this->assertContains('waterfowl-links__link--wide', $block['daily-round']['#attributes']['class']);
    $this->assertContains('sales', $keys);
    $this->assertSame('details', $block['more']['#type']);
    $this->assertSame(['move', 'band-check', 'flocks', 'reports', 'hatches', 'plan'], Element::children($block['more']['links']));
    $this->assertNotContains('move', $keys);
  }

  /**
   * The day and the reminders are above the feed, also in the evening.
   */
  public function testRoundOrder(): void {
    $flock = $this->createFlock('Farm ducks');
    \Drupal::configFactory()->getEditable('farm_waterfowl.settings')->set('feed_groups', [['flocks' => [(int) $flock->id()], 'unit' => 'lb']])->save();
    $time = $this->createMock(TimeInterface::class);
    foreach (['08:00' => ['day', 'flocks', 'feed'], '19:00' => ['day', 'feed', 'flocks']] as $hour => $order) {
      $time->method('getCurrentTime')->willReturn(strtotime("yesterday $hour"));
      $this->container->set('datetime.time', $time);
      $state = (new FormState())->addBuildInfo('args', ['daily_round']);
      $form = \Drupal::formBuilder()->buildForm(QuickForm::class, $state);
      $this->assertSame($order, array_values(array_intersect(Element::children($form, TRUE), $order)), $hour);
      $time = $this->createMock(TimeInterface::class);
    }
  }

  /**
   * The buyer box offers earlier names once, with the last buyer on top.
   */
  public function testBuyers(): void {
    $sell = fn (string $buyer, int $days) => \Drupal::service(SaleRecorder::class)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'timestamp' => \Drupal::time()->getCurrentTime() - $days * 86400,
      'sale' => ['eggs' => ['number' => '12']],
      'buyer' => ['name' => $buyer],
    ]);
    $sell('Ann Smith', 9);
    $sell('Bo', 8);
    $sell('ann smith', 7);
    $sell('', 6);
    $state = (new FormState())->addBuildInfo('args', ['sales']);
    $form = \Drupal::formBuilder()->buildForm(QuickForm::class, $state);
    $this->assertSame('waterfowl-buyers', $form['buyer']['name']['#attributes']['list']);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($form['buyer']['names']);
    preg_match_all('/<option value="([^"]*)"/', $html, $matches);
    // The spelling used last is the one that is offered.
    $this->assertSame(['ann smith', 'Bo'], $matches[1]);
    $this->assertStringContainsString('<datalist id="waterfowl-buyers">', $html);
  }

}
