<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Draws an egg that cracks as its day comes near.
 */
final class EggArt {

  /**
   * Get how far it is cracked: 0 is whole, and 3 is open.
   *
   * @param int $days
   *   How many days are left. Below zero the hatch is late.
   */
  public static function cracks(int $days): int {
    return match (TRUE) {
      $days <= 0 => 3,
      $days === 1 => 2,
      $days <= 3 => 1,
      default => 0,
    };
  }

  /**
   * Draw it. The picture says nothing that the text beside it doesn't.
   */
  public static function svg(int $cracks): string {
    $egg = $cracks === 3
      ? '<path d="M9 28l7 5 7-6 8 7 8-6c-1 10-7 16-15 16S10 38 9 28z"/><path d="M10 20C13 11 18 4 24 4s11 7 14 16l-7 5-8-7-7 6z" transform="rotate(-14 24 20)"/>'
      : '<path d="M24 4c8 0 15 14 15 24 0 10-7 16-15 16S9 38 9 28C9 18 16 4 24 4z"/>';
    $lines = ['', 'M26 6l-4 6 5 4-3 5', 'M26 6l-4 6 5 4-3 5M10 25l6 4 5-5 5 6 5-5 7 4', ''][$cracks];
    return '<svg viewBox="0 0 48 48" aria-hidden="true" focusable="false" fill="currentColor">' . $egg . ($lines ? '<path d="' . $lines . '" class="hatch-egg__crack" fill="none"/>' : '') . '</svg>';
  }

}
