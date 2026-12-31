<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\DrupalSelenium2Driver;
use Drupal\Tests\farm_test\FunctionalJavascript\FarmWebDriverTestBase;
use Drupal\farm_waterfowl\RoundRecorder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the list for buyers in a browser.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class AheadTest extends FarmWebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['farm_waterfowl', 'farm_manager'];

  /**
   * The text can be changed and copied, also without HTTPS.
   */
  public function testCopy(): void {
    $this->drupalLogin($this->createUser([], NULL, FALSE, ['roles' => ['farm_manager']]));
    \Drupal::service(RoundRecorder::class)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'stock' => ['table' => '60'],
    ]);
    $this->drupalGet('farm/waterfowl/for-sale');
    $page = $this->getSession()->getPage();
    $box = $page->findById('waterfowl-for-sale');
    $this->assertStringContainsString('- 60 table eggs', $box->getValue());
    $box->setValue('Two dozen left');
    $page->pressButton('Copy');
    $this->assertTrue($page->waitFor(5, fn () => $page->find('css', '.for-sale__buttons [role="status"]')->getText() === 'Copied.'));
    // Paste it, to see that it is what was in the box.
    $this->getSession()->executeScript("const box = document.createElement('textarea'); box.id = 'paste'; document.body.append(box);");
    $page->findById('paste')->focus();
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(DrupalSelenium2Driver::class, $driver);
    $driver->getWebDriverSession()->element('css selector', '#paste')->postValue(['text' => "\u{E009}v\u{E000}"]);
    $this->assertSame('Two dozen left', $page->findById('paste')->getValue());
  }

}
