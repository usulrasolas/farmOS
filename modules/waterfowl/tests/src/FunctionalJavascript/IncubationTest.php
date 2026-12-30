<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use Drupal\Tests\farm_test\FunctionalJavascript\FarmWebDriverTestBase;
use Drupal\asset\Entity\Asset;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the incubation form in a browser.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class IncubationTest extends FarmWebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['farm_waterfowl', 'farm_worker'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Asset::create(['type' => 'group', 'name' => 'Call ducks'])->save();
    $this->drupalLogin($this->createUser([], NULL, FALSE, ['roles' => ['farm_worker']]));
    $this->drupalGet('quick/incubation');
  }

  /**
   * Wait for the status line to say something.
   */
  protected function waitForStatus(string $text): void {
    $status = "document.querySelector('.daily-round__status')?.textContent";
    $this->assertTrue($this->getSession()->wait(10000, "($status ?? '').includes('$text')"), (string) $this->getSession()->evaluateScript($status));
  }

  /**
   * Set eggs from the call ducks.
   */
  protected function setEggs(string $number, int $days_ago = 0): void {
    $page = $this->getSession()->getPage();
    $page->selectFieldOption('Laid by', 'Call ducks');
    if ($page->findField('Breed')->getValue() === '') {
      $page->selectFieldOption('Breed', 'Call duck');
    }
    $page->fillField('Eggs', $number);
    if ($days_ago) {
      $date = (new \DateTimeImmutable("-$days_ago days"))->format('Y-m-d');
      $this->getSession()->executeScript("document.querySelector('[name=\"set[date]\"]').value = '$date';");
    }
    $page->find('css', '.daily-round [type=submit]')->press();
  }

  /**
   * A new batch shows up by itself, and can then be candled.
   */
  public function testSetAndCandle(): void {
    $this->setEggs('12');
    $this->waitForStatus('Set 12 eggs');
    $this->assertSession()->waitForText('12 of 12 eggs left');
    $page = $this->getSession()->getPage();
    $page->fillField('Clear', '3');
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Candled');
    $this->assertSession()->waitForText('9 of 12 eggs left');
    $this->assertSession()->pageTextContains('75.0% fertile');

    // The breed that was last set from a flock is filled in.
    $page->find('css', 'details.daily-round__flock > summary')->click();
    $page->selectFieldOption('Laid by', 'Call ducks');
    $this->assertSame('Call duck', $page->findField('Breed')->getValue());
  }

  /**
   * Young that hatched under a parent are saved, with the breed filled in.
   */
  public function testBrood(): void {
    $this->setEggs('12');
    $this->waitForStatus('Set 12 eggs');
    $this->assertSession()->waitForText('12 of 12 eggs left');
    $page = $this->getSession()->getPage();
    $page->find('css', 'details:has([name="brood[breed]"]) > summary')->click();
    $page->selectFieldOption('brood[flock]', 'Call ducks');
    $this->assertSame('Call duck', $page->findField('brood[breed]')->getValue());
    $this->assertSame('', $page->findField('set[breed]')->getValue());
    $page->fillField('brood[hatched]', '5');
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Hatched 5 under Call ducks');
  }

  /**
   * An entry made without a connection sends itself later, once.
   */
  public function testNoConnection(): void {
    $this->getSession()->executeScript("window.fetch = () => Promise.reject(new TypeError('offline'));");
    $this->setEggs('12');
    $this->waitForStatus('kept on this phone');

    // The daily round has its own storage and leaves this entry alone.
    $this->drupalGet('quick/daily_round');
    $this->assertSession()->pageTextNotContains('kept on this phone');

    $this->drupalGet('quick/incubation');
    $this->waitForStatus('Set 12 eggs');
    $batches = \Drupal::entityQuery('asset')->accessCheck(FALSE)->condition('type', 'egg_batch')->count()->execute();
    $this->assertSame(1, (int) $batches);
  }

  /**
   * A tick box can be put back after the server refuses the entry.
   */
  public function testRefused(): void {
    $this->setEggs('12', 25);
    $this->waitForStatus('Set 12 eggs');
    $this->assertSession()->waitForText('12 of 12 eggs left');
    $page = $this->getSession()->getPage();
    $page->fillField('Clear', '13');
    $page->checkField('Moved to the hatcher');
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('has left, which is 12');
    $this->assertFalse($page->findField('Moved to the hatcher')->isChecked());
    $page->pressButton('Change it');
    $this->assertTrue($page->findField('Moved to the hatcher')->isChecked());
    $this->assertSame('13', $page->findField('Clear')->getValue());
  }

  /**
   * What hatched goes to the brooder, unless that is switched off.
   */
  public function testBrooder(): void {
    $this->setEggs('12', 28);
    $this->waitForStatus('Set 12 eggs');
    $this->assertSession()->waitForText('12 of 12 eggs left');
    $page = $this->getSession()->getPage();
    $this->assertTrue($page->findField('They are in the brooder')->isChecked());
    // It is on from the start, so by itself there is nothing to keep.
    $page->fillField('Clear', '1');
    $page->fillField('Clear', '');
    $this->getSession()->reload();
    $this->assertTrue($page->findField('They are in the brooder')->isChecked());
    $page->fillField('Hatched', '9');
    $page->uncheckField('They are in the brooder');
    $this->getSession()->reload();
    $this->assertSame('9', $page->findField('Hatched')->getValue());
    $this->assertFalse($page->findField('They are in the brooder')->isChecked());
    $page->checkField('They are in the brooder');
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('In the brooder');
  }

}
