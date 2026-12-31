<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use Drupal\Tests\farm_test\FunctionalJavascript\FarmWebDriverTestBase;
use Drupal\asset\Entity\Asset;

/**
 * Base class for tests of the daily round in a browser.
 */
abstract class RoundBrowserTestBase extends FarmWebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['farm_waterfowl', 'farm_worker'];

  /**
   * Name of the table egg box.
   */
  protected string $eggs;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $flock = Asset::create(['type' => 'group', 'name' => 'Farm ducks']);
    $flock->save();
    $this->eggs = "flocks[{$flock->id()}][table]";
    $this->drupalLogin($this->createUser([], NULL, FALSE, ['roles' => ['farm_worker']]));
    $this->drupalGet('quick/daily_round');
  }

  /**
   * Count the logs on the server.
   */
  protected function logCount(): int {
    return (int) \Drupal::entityTypeManager()->getStorage('log')->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Type a number of table eggs and press Save.
   */
  protected function saveEggs(string $number): void {
    $page = $this->getSession()->getPage();
    $page->fillField($this->eggs, $number);
    $page->find('css', '.daily-round [type=submit]')->press();
  }

  /**
   * Wait for the status line to say something.
   */
  protected function waitForStatus(string $text): void {
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.daily-round__status').textContent.includes('$text')"), $this->getSession()->evaluateScript("document.querySelector('.daily-round__status').textContent"));
  }

  /**
   * Check the state of every message, which a theme uses to style them.
   */
  protected function assertStates(string ...$states): void {
    $this->assertSame($states, $this->getSession()->evaluateScript("Array.from(document.querySelectorAll('.daily-round__status > div'), (line) => line.className.replace('daily-round__line--', ''))"));
  }

  /**
   * Get the value of the table egg box.
   */
  protected function eggValue(): string {
    return $this->getSession()->getPage()->findField($this->eggs)->getValue();
  }

  /**
   * Replace the browser's way to reach the server.
   */
  protected function setNetwork(string $fetch): void {
    $this->getSession()->executeScript("window.realFetch = window.realFetch || window.fetch; window.fetch = $fetch;");
  }

  /**
   * Put the flock in a feeding group, and open the form.
   */
  protected function openWithFeed(string $unit = 'lb', array $feeds = ['Waterfowl', 'Scratch']): void {
    \Drupal::configFactory()->getEditable('farm_waterfowl.settings')
      ->set('feeds', $feeds)
      ->set('feed_groups', [['flocks' => [(int) explode(']', substr($this->eggs, strlen('flocks[')))[0]], 'unit' => $unit]])
      ->save();
    $this->drupalGet('quick/daily_round');
  }

}
