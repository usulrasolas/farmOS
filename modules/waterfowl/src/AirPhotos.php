<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\File\FileUrlGeneratorInterface;

/**
 * Finds the air photos that the site can show on its maps.
 *
 * Each photo is a folder of map tiles with a layer.json that describes it, made
 * by scripts/air_photos.py. The site serves them by itself, so that maps have a
 * background without internet.
 */
class AirPhotos {

  /**
   * Where the folders are.
   */
  public const string FOLDER = 'public://air-photos';

  public function __construct(
    protected FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * Get the map layers, from the bottom to the top.
   *
   * @return array
   *   A list of layers with a title, attribution, url, extent, min_zoom,
   *   max_zoom and visible. The title and attribution are safe HTML.
   */
  public function layers(): array {
    $layers = [];
    foreach (is_dir(self::FOLDER) ? (scandir(self::FOLDER) ?: []) : [] as $name) {
      $file = self::FOLDER . '/' . $name . '/layer.json';
      // The name becomes a part of an address.
      if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $name) || !is_readable($file)) {
        continue;
      }
      $layer = Json::decode((string) file_get_contents($file));
      if (!is_array($layer) || !$this->isValid($layer)) {
        continue;
      }
      $layers[] = [
        'title' => Html::escape($layer['title']),
        'attribution' => Html::escape($layer['attribution']),
        // Browsers keep tiles for weeks. A photo that was made again gets a new
        // address, so that a map never mixes its old and new tiles.
        'url' => $this->fileUrlGenerator->generateString(self::FOLDER . '/' . $name) . '/{z}/{x}/{y}.webp?v=' . filemtime($file),
        'extent' => array_map(floatval(...), $layer['extent']),
        'min_zoom' => $layer['min_zoom'],
        'max_zoom' => $layer['max_zoom'],
        'visible' => !empty($layer['visible']),
        'weight' => (int) ($layer['weight'] ?? 0),
      ];
    }
    usort($layers, fn (array $a, array $b) => [$a['weight'], $a['title']] <=> [$b['weight'], $b['title']]);
    return $layers;
  }

  /**
   * Check that a description has all that a map needs.
   */
  protected function isValid(array $layer): bool {
    $extent = $layer['extent'] ?? NULL;
    return is_string($layer['title'] ?? NULL)
      && is_string($layer['attribution'] ?? NULL)
      && is_int($layer['min_zoom'] ?? NULL)
      && is_int($layer['max_zoom'] ?? NULL)
      && $layer['min_zoom'] >= 0
      && $layer['min_zoom'] <= $layer['max_zoom']
      && is_array($extent)
      && array_is_list($extent)
      && count(array_filter($extent, is_numeric(...))) === 4
      && count($extent) === 4;
  }

}
