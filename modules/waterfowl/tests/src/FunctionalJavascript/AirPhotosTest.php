<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use Drupal\Component\Serialization\Json;
use Drupal\Tests\farm_test\FunctionalJavascript\FarmWebDriverTestBase;
use Drupal\asset\Entity\Asset;
use Drupal\farm_waterfowl\AirPhotos;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the air photos on a map in a browser.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class AirPhotosTest extends FarmWebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['farm_waterfowl', 'farm_land', 'farm_ui_dashboard', 'farm_ui_map'];

  /**
   * Tests that the photos lie between the base map and the locations.
   */
  public function testMap(): void {
    foreach (['summer' => TRUE, 'winter' => FALSE] as $name => $visible) {
      mkdir(AirPhotos::FOLDER . '/' . $name, 0775, TRUE);
      file_put_contents(AirPhotos::FOLDER . '/' . $name . '/layer.json', Json::encode([
        'title' => ucfirst($name),
        'attribution' => 'USDA',
        'extent' => [-10484714, 4241949, -10482879, 4243783],
        'min_zoom' => 13,
        'max_zoom' => 19,
        'visible' => $visible,
      ]));
    }
    $land = Asset::create([
      'type' => 'land',
      'land_type' => 'property',
      'name' => 'Farm',
      'is_location' => TRUE,
      'is_fixed' => TRUE,
      'intrinsic_geometry' => 'POLYGON((-94.177 35.575, -94.175 35.575, -94.175 35.576, -94.177 35.575))',
    ]);
    $land->save();
    $this->drupalLogin($this->createUser([], NULL, TRUE));
    $this->drupalGet($land->toUrl());

    $layers = 'farmOS.map.instances[0].map.getAllLayers()';
    $this->assertTrue($this->getSession()->wait(10000, "typeof farmOS !== 'undefined' && farmOS.map.instances.length && $layers.some((layer) => layer.get('title') === 'All locations')"));
    $found = $this->getSession()->evaluateScript("$layers.map((layer) => [layer.get('title'), layer.getVisible()])");
    $this->assertSame([['OpenStreetMap', TRUE], ['Summer', TRUE], ['Winter', FALSE]], array_slice($found, 0, 3));
    $this->assertContains('All locations', array_column(array_slice($found, 3), 0));

    // Closer up than the photo goes, the map enlarges the deepest tiles.
    $tile = $this->getSession()->evaluateScript("(() => { const grid = {$layers}[1].getSource().getTileGrid(); return [grid.getMinZoom(), grid.getMaxZoom(), grid.getZForResolution(0.01)]; })()");
    $this->assertSame([13, 19, 19], $tile);
  }

}
