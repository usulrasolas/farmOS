<?php

declare(strict_types=1);

namespace Drupal\duckduckos\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Tells a phone how to put the site on its home screen.
 */
class HomeScreenController {

  /**
   * Get the address of an icon, which changes with the icon.
   */
  public static function icon(string $file): string {
    return base_path() . \Drupal::service('extension.list.module')->getPath('duckduckos') . "/images/$file?v=" . substr(md5_file(dirname(__DIR__, 2) . "/images/$file"), 0, 8);
  }

  /**
   * Describe the site for the home screen of a phone.
   */
  public function manifest(): JsonResponse {
    $icons = [];
    foreach ([192, 512] as $size) {
      foreach (['any' => "icon-$size.png", 'maskable' => "icon-$size-full.png"] as $purpose => $file) {
        $icons[] = ['src' => self::icon($file), 'sizes' => "{$size}x$size", 'type' => 'image/png', 'purpose' => $purpose];
      }
    }
    return new JsonResponse([
      'name' => 'DuckDuckOS',
      'short_name' => 'DuckDuckOS',
      'id' => base_path(),
      'start_url' => base_path(),
      'scope' => base_path(),
      'display' => 'standalone',
      'background_color' => '#2E2148',
      'theme_color' => '#2E2148',
      'icons' => $icons,
    ]);
  }

}
