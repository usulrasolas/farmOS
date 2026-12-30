<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use Drupal\Tests\farm_test\FunctionalJavascript\FarmWebDriverTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the purchases form in a browser.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class PurchasesTest extends FarmWebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['farm_waterfowl', 'farm_worker'];

  /**
   * Wait for the status line to say something.
   */
  protected function waitForStatus(string $text): void {
    $status = "document.querySelector('.daily-round__status')?.textContent";
    $this->assertTrue($this->getSession()->wait(10000, "($status ?? '').includes('$text')"), (string) $this->getSession()->evaluateScript($status));
  }

  /**
   * The same feed takes two taps the next time, and a double tap is harmless.
   */
  public function testRepeat(): void {
    $this->drupalLogin($this->createUser([], NULL, FALSE, ['roles' => ['farm_worker', 'waterfowl_money']]));
    $this->drupalGet('quick/purchases');
    $page = $this->getSession()->getPage();
    $save = fn () => $page->find('css', '.daily-round [type=submit]');
    $page->selectFieldOption('bought[feed1][feed]', 'Waterfowl');
    $page->fillField('bought[feed1][bags]', '4');
    $page->fillField('bought[feed1][size]', '50');
    $page->fillField('bought[feed1][cost]', '72');
    $page->fillField('bought[item1][name]', 'Straw');
    $page->fillField('bought[item1][cost]', '8');
    $this->assertSame('Save 2 entries', $save()->getValue());
    $save()->press();
    $this->waitForStatus('Bought 4 × 50 lb Waterfowl, $72.00 ($0.36 a lb)');

    $this->assertNotNull($this->assertSession()->waitForButton('Waterfowl · 4 × 50 lb · $72.00'));
    $page->pressButton('Waterfowl · 4 × 50 lb · $72.00');
    $page->pressButton('Waterfowl · 4 × 50 lb · $72.00');
    $this->assertSame('Save 1 entry', $save()->getValue());
    $save()->press();
    $this->waitForStatus('Bought 4 × 50 lb Waterfowl, $72.00');
    $this->assertCount(3, \Drupal::entityQuery('log')->accessCheck(FALSE)->condition('type', 'waterfowl_purchase')->execute());
  }

}
