<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Reads band numbers the way they are typed on a phone.
 *
 * Bands are separated by commas or new lines. A band can be any text, such as
 * "17" or "red 17". A run is typed as "101 to 130" or "red 101 to 130". A dash
 * isn't read as a run, because it can be part of a band number.
 */
class BandList {

  /**
   * Most bands accepted at once, to catch slips such as "1 to 1000".
   */
  public const int MAX = 300;

  /**
   * Longest band accepted.
   */
  public const int MAX_LENGTH = 64;

  /**
   * Split text into bands, in the order in which they were typed.
   *
   * @return string[]
   *   The bands. One that was typed twice is in the list twice.
   *
   * @throws \RangeException
   *   If a run goes down, or there are too many bands. The message is the part
   *   that couldn't be read, or empty if there are too many.
   */
  public static function parse(string $text): array {
    $bands = [];
    foreach (preg_split('/[,;\r\n]+/', $text) ?: [] as $part) {
      $part = trim((string) preg_replace('/\s+/u', ' ', $part));
      if ($part === '') {
        continue;
      }
      $run = [$part];
      if (preg_match('/^(.*?)(\d{1,9}) ?(?:to|\.\.) ?(?:\1)?(\d{1,9})$/iuD', $part, $match)) {
        [, $prefix, $first, $last] = $match;
        if ((int) $last < (int) $first) {
          throw new \RangeException($part);
        }
        if ((int) $last - (int) $first >= self::MAX) {
          throw new \RangeException();
        }
        // Keep leading zeros, so that 008 to 010 gives 008, 009 and 010.
        $run = array_map(
          fn (int $number) => $prefix . str_pad((string) $number, strlen($first), '0', STR_PAD_LEFT),
          range((int) $first, (int) $last),
        );
      }
      array_push($bands, ...$run);
      if (count($bands) > self::MAX) {
        throw new \RangeException();
      }
    }
    return $bands;
  }

  /**
   * Get the form of a band used to compare it, which ignores case and spaces.
   */
  public static function key(string $band): string {
    return mb_strtolower((string) preg_replace('/\s+/u', '', $band));
  }

}
