<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use Drupal\Tests\farm_test\FunctionalJavascript\FarmWebDriverTestBase;
use Drupal\asset\Entity\Asset;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the birds form and the band check in a browser.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class BirdsTest extends FarmWebDriverTestBase {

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
    $this->drupalGet('quick/birds');
  }

  /**
   * Press Save and wait for the status line to say something.
   */
  protected function save(string $text): void {
    $this->getSession()->getPage()->find('css', '.daily-round [type=submit]')->press();
    $status = "document.querySelector('.daily-round__status')?.textContent";
    $this->assertTrue($this->getSession()->wait(10000, "($status ?? '').includes('$text')"), (string) $this->getSession()->evaluateScript($status));
  }

  /**
   * Add birds, check them, and settle the one that is missing.
   */
  public function testAddAndCheck(): void {
    $page = $this->getSession()->getPage();
    $page->fillField('add[bands]', '1 to 3, red 11');
    $page->selectFieldOption('add[breed]', 'Call duck');
    $page->selectFieldOption('add[flock]', 'Call ducks');
    $this->save('Added 4: Call duck');

    $this->drupalGet('quick/band_check');
    $page->find('css', 'details.band-check > summary')->click();
    $find = $page->find('css', '.band-check__find');
    // Typing narrows the list, and Enter ticks only a whole band.
    $find->setValue('1');
    $this->assertFalse($page->findField('2')->isVisible());
    $this->assertTrue($page->findField('red 11')->isVisible());
    $press = function (string $band) use ($find) {
      $find->setValue($band);
      $this->getSession()->executeScript("document.querySelector('.band-check__find').dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));");
    };
    $press('1');
    $press('RED11');
    $press('99');
    $this->assertTrue($page->findField('1')->isChecked());
    $this->assertTrue($page->findField('red 11')->isChecked());
    $this->assertTrue($page->findField('2')->isVisible());
    $this->assertSame('99', $page->find('css', 'textarea[name$="[other]"]')->getValue());
    $page->checkField('2');
    $this->save('3 of 4 seen, 1 not on the list');

    $this->assertSession()->waitForField('Call duck 3');
    $page->selectFieldOption('Call duck 3', 'Died');
    $this->save('Died: Call duck 3');
    $this->assertSession()->waitForText('3 banded');
    $this->assertSession()->fieldNotExists('Call duck 3');
  }

  /**
   * Bands entered without a connection are saved later, once.
   */
  public function testNoConnection(): void {
    $page = $this->getSession()->getPage();
    $this->getSession()->executeScript("window.fetch = () => Promise.reject(new TypeError('offline'));");
    $page->fillField('add[bands]', '1 to 3');
    $page->selectFieldOption('add[breed]', 'Call duck');
    $page->selectFieldOption('add[flock]', 'Call ducks');
    $this->save('kept on this phone');
    $this->drupalGet('quick/birds');
    $this->assertSession()->waitForText('Added 3: Call duck');
    $this->drupalGet('quick/birds');
    $birds = \Drupal::entityQuery('asset')->accessCheck(FALSE)->condition('type', 'animal')->count()->execute();
    $this->assertSame(3, (int) $birds);
  }

}
