<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\farm_map\Event\MapRenderEvent;
use Drupal\farm_waterfowl\AirPhotos;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the air photos on maps.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class AirPhotosTest extends WaterfowlTestBase {

  /**
   * Add a folder with a description of a photo.
   */
  protected function addPhoto(string $name, array|string $layer): void {
    mkdir(AirPhotos::FOLDER . '/' . $name, 0775, TRUE);
    file_put_contents(AirPhotos::FOLDER . '/' . $name . '/layer.json', is_string($layer) ? $layer : Json::encode($layer));
  }

  /**
   * Render a map and get what it attaches.
   */
  protected function attached(): array {
    $type = $this->container->get('entity_type.manager')->getStorage('map_type')->create(['id' => 'test', 'label' => 'Test']);
    $event = new MapRenderEvent($type, ['#attributes' => ['id' => 'map']], $this->container->get('entity_type.manager'));
    $this->container->get('event_dispatcher')->dispatch($event, MapRenderEvent::EVENT_NAME);
    return $event->element['#attached'] ?? [];
  }

  /**
   * Tests the layers and their order, and that broken folders are left out.
   */
  public function testLayers(): void {
    $this->assertNotContains('farm_waterfowl/air_photos', $this->attached()['library'] ?? []);

    $good = [
      'title' => 'Summer <2023>',
      'attribution' => 'USDA & others',
      'extent' => [-10484714.3, 4241949.3, -10482879, 4243783.8],
      'min_zoom' => 13,
      'max_zoom' => 19,
      'weight' => 5,
      'visible' => TRUE,
    ];
    $this->addPhoto('summer', $good);
    $this->addPhoto('bottom', ['title' => 'Bottom', 'weight' => -1, 'visible' => FALSE] + $good);
    $this->addPhoto('not-json', 'hello');
    $this->addPhoto('no-extent', ['extent' => [1, 2, 3]] + $good);
    $this->addPhoto('bad-extent', ['extent' => [1, 2, 3, 'x']] + $good);
    $this->addPhoto('bad-zoom', ['min_zoom' => 20] + $good);
    $this->addPhoto('bad name', $good);

    $layers = \Drupal::service(AirPhotos::class)->layers();
    $this->assertSame(['Bottom', 'Summer &lt;2023&gt;'], array_column($layers, 'title'));
    $this->assertSame([FALSE, TRUE], array_column($layers, 'visible'));
    $this->assertSame('USDA &amp; others', $layers[1]['attribution']);
    $made = filemtime(AirPhotos::FOLDER . '/summer/layer.json');
    $this->assertStringEndsWith('/air-photos/summer/{z}/{x}/{y}.webp?v=' . $made, $layers[1]['url']);
    $this->assertStringStartsWith('/', $layers[1]['url']);

    $attached = $this->attached();
    $this->assertContains('farm_waterfowl/air_photos', $attached['library']);
    $this->assertSame($layers, $attached['drupalSettings']['farm_map']['behaviors']['air_photos']['layers']);
  }

}
