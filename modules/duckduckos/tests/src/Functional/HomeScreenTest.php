<?php

declare(strict_types=1);

namespace Drupal\Tests\duckduckos\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\Tests\farm_test\Functional\FarmBrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a phone can put the site on its home screen.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class HomeScreenTest extends FarmBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['duckduckos'];

  /**
   * A phone finds the name, the start page and icons that exist.
   */
  public function testManifest(): void {
    $this->drupalGet('user/login');
    $page = $this->getSession()->getPage();
    $this->assertSame('yes', $page->find('css', 'meta[name="apple-mobile-web-app-capable"]')->getAttribute('content'));
    $touch = $page->find('css', 'link[rel="apple-touch-icon"]')->getAttribute('href');
    // The phone asks for the file without a login.
    $this->drupalGet($this->getAbsoluteUrl($page->find('css', 'link[rel="manifest"]')->getAttribute('href')));
    $this->assertSession()->statusCodeEquals(200);
    $manifest = Json::decode($this->getSession()->getPage()->getContent());
    $this->assertSame('DuckDuckOS', $manifest['short_name']);
    $this->assertSame('standalone', $manifest['display']);
    $this->assertSame(base_path(), $manifest['start_url']);
    foreach ([...array_column($manifest['icons'], 'sizes', 'src'), ...[$touch => '180x180']] as $url => $size) {
      $file = $this->root . '/' . substr(strtok($url, '?'), strlen(base_path()));
      $this->assertSame($size, implode('x', array_slice(getimagesize($file), 0, 2)));
    }
  }

}
