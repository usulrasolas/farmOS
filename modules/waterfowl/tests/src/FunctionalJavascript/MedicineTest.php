<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use Drupal\Tests\farm_test\FunctionalJavascript\FarmWebDriverTestBase;
use Drupal\asset\Entity\Asset;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the medicine form in a browser.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class MedicineTest extends FarmWebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['farm_waterfowl', 'farm_worker'];

  /**
   * Press Save and wait for the status line to say something.
   */
  protected function save(string $text): void {
    $this->getSession()->getPage()->find('css', '.daily-round [type=submit]')->press();
    $status = "document.querySelector('.daily-round__status')?.textContent";
    $this->assertTrue($this->getSession()->wait(10000, "($status ?? '').includes('$text')"), (string) $this->getSession()->evaluateScript($status));
  }

  /**
   * A worker gives medicine, sees the hold, enters the days and clears it.
   */
  public function testMedicine(): void {
    Asset::create(['type' => 'group', 'name' => 'Farm ducks'])->save();
    $this->drupalLogin($this->createUser([], NULL, FALSE, ['roles' => ['farm_worker']]));
    $this->drupalGet('quick/medicine');
    $page = $this->getSession()->getPage();
    $page->selectFieldOption('give[who]', 'Farm ducks');
    $page->fillField('give[product]', 'Product X');
    $page->checkField('give[once]');
    $this->assertSame('Save 1 entry', $page->find('css', '.daily-round [type=submit]')->getValue());
    $this->save('Medicine: Product X, Farm ducks');

    $this->assertSession()->waitForText('no end until');
    $this->drupalGet('quick/daily_round');
    $this->assertSession()->pageTextContains('Don’t sell eggs from Farm ducks');
    $page->clickLink('Don’t sell eggs from Farm ducks');

    $page->find('css', 'input[name$="[egg_days]"][name^="treated"]')->setValue('4');
    $this->save('label or your vet');
    $page->pressButton('Change it');
    $page->find('css', 'input[name^="treated"][name$="[source]"][value=vet]')->click();
    $this->save('Medicine: Product X');
    $this->assertSession()->waitForText('laid before');
    $page->find('css', 'summary:contains("Change or clear")') ?: $this->fail('No way to change it.');
    if (!$page->find('css', 'input[name^="treated"][value=clear]')->isVisible()) {
      $page->find('css', 'summary:contains("Change or clear")')->click();
    }
    $page->find('css', 'input[name^="treated"][value=clear]')->click();
    $page->find('css', 'input[name^="treated"][name$="[why]"]')->setValue('The vet said so');
    $this->save('Medicine: Product X');
    $this->drupalGet('quick/daily_round');
    $this->assertSession()->pageTextNotContains('Don’t sell');
  }

}
