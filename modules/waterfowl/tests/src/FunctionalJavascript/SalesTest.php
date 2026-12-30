<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use Drupal\Tests\farm_test\FunctionalJavascript\FarmWebDriverTestBase;
use Drupal\asset\Entity\Asset;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the sales form in a browser.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class SalesTest extends FarmWebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['farm_waterfowl', 'farm_worker'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Asset::create(['type' => 'group', 'name' => 'Farm ducks'])->save();
    $this->drupalLogin($this->createUser([], NULL, FALSE, ['roles' => ['farm_worker', 'waterfowl_money']]));
    $this->drupalGet('quick/sales');
  }

  /**
   * Wait for the status line to say something.
   */
  protected function waitForStatus(string $text): void {
    $status = "document.querySelector('.daily-round__status')?.textContent";
    $this->assertTrue($this->getSession()->wait(10000, "($status ?? '').includes('$text')"), (string) $this->getSession()->evaluateScript($status));
  }

  /**
   * Press Save.
   */
  protected function save(): void {
    $this->getSession()->getPage()->find('css', '.daily-round [type=submit]')->press();
  }

  /**
   * A dozen takes two taps, and so does the same sale with its price next time.
   */
  public function testTwoTaps(): void {
    $page = $this->getSession()->getPage();
    $page->pressButton('12 eggs');
    $this->assertSame('Save 1 entry', $page->find('css', '.daily-round [type=submit]')->getValue());
    $this->save();
    $this->waitForStatus('Sold 12 table eggs');

    $page->find('css', '[name="sale[eggs][kind]"][value=hatching]')->click();
    $page->fillField('sale[eggs][number]', '6');
    $page->fillField('sale[eggs][price]', '9');
    $this->save();
    $this->waitForStatus('Sold 6 hatching eggs, $9.00');
    $this->assertSession()->waitForButton('6 hatching · $9.00');
    $page->pressButton('6 hatching · $9.00');
    $this->save();
    $this->waitForStatus('Sold 6 hatching eggs, $9.00');
    $this->assertCount(3, \Drupal::entityQuery('log')->accessCheck(FALSE)->condition('type', 'waterfowl_sale')->execute());
  }

  /**
   * A promise is handed over with one tap.
   */
  public function testPromise(): void {
    $page = $this->getSession()->getPage();
    $page->pressButton('24 eggs');
    $page->find('css', 'summary:contains("Buyer, or promised")')->click();
    $page->fillField('buyer[name]', 'Sam');
    $today = date('Y-m-d');
    $this->getSession()->executeScript("document.querySelector('[name=\"buyer[promise]\"]').value = '$today';");
    $this->save();
    $this->waitForStatus('Promised 24 table eggs to Sam');
    $this->assertNotNull($this->assertSession()->waitForElement('css', '.sales__done'));
    $page->find('css', '.sales__done')->press();
    $this->waitForStatus('Sold 24 table eggs to Sam');
    $this->assertSession()->elementNotExists('css', '.sales__promise');
  }

  /**
   * The price list fills in the total until another one is typed.
   */
  public function testPriceList(): void {
    $this->config('farm_waterfowl.settings')->set('prices', [
      ['kind' => 'table_eggs', 'breed' => '', 'weeks' => 0, 'price' => '5', 'per' => 12],
      ['kind' => 'hatching_eggs', 'breed' => '', 'weeks' => 0, 'price' => '2', 'per' => 1],
    ])->save();
    $this->drupalGet('quick/sales');
    $page = $this->getSession()->getPage();
    $total = fn () => $page->findField('sale[eggs][price]')->getValue();
    $page->fillField('sale[eggs][number]', '30');
    $this->assertSame('12.50', $total());
    $page->find('css', 'input[name="sale[eggs][kind]"][value="hatching"]')->click();
    $this->assertSame('60.00', $total());
    $page->fillField('sale[eggs][price]', '50');
    $page->fillField('sale[eggs][number]', '31');
    $this->assertSame('50', $total());
  }

}
