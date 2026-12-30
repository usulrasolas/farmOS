<?php

declare(strict_types=1);

namespace Drupal\Tests\duckduckos\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the stylesheets name the current content of each file.
 */
#[Group('farm')]
class StampTest extends UnitTestCase {

  /**
   * A stale hash would leave browsers showing the old file for a year.
   */
  public function testEveryAddressHasTheCurrentHash(): void {
    $module = dirname(__DIR__, 3);
    foreach (glob($module . '/css/*.css') as $sheet) {
      preg_match_all('/url\("\.\.\/([^"?]+)(?:\?v=([0-9a-f]+))?"\)/', file_get_contents($sheet), $urls, PREG_SET_ORDER);
      $this->assertNotEmpty($urls);
      foreach ($urls as $url) {
        $this->assertSame(substr(md5_file("$module/$url[1]"), 0, 8), $url[2] ?? '', "$url[1] changed. Run: php scripts/stamp.php");
      }
    }
  }

}
