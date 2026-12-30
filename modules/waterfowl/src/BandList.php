<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Reads bands the way they are typed on a phone.
 *
 * A band is a color and a number, and either can be missing. "Red 5", "5 red"
 * and "red5" are the same band, and "Blue 5" is another one. The number can be
 * any text, such as "A7". Only the colors from the settings are recognized. The
 * rest of the text is the number.
 *
 * Bands are separated by commas or new lines. A run is typed as "101 to 130" or
 * "red 101 to 130". A dash isn't read as a run, because it can be part of a
 * band number.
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
   * @param string $text
   *   The text.
   * @param string[] $colors
   *   The colors that are recognized.
   * @param string $picked
   *   The color of the bands that are typed without one.
   *
   * @return string[]
   *   The bands, with the color first. One that was typed twice is in the list
   *   twice.
   *
   * @throws \RangeException
   *   If a run goes down, or there are too many bands. The message is the part
   *   that couldn't be read, or empty if there are too many.
   * @throws \DomainException
   *   If a band is typed with another color than the picked one. The message is
   *   that band.
   */
  public static function parse(string $text, array $colors = [], string $picked = ''): array {
    $bands = [];
    foreach (preg_split('/[,;\r\n]+/', $text) ?: [] as $part) {
      $part = self::tidy($part);
      if ($part === '') {
        continue;
      }
      [$color, $number] = self::split($part, $colors);
      if ($color !== '' && $picked !== '' && $color !== $picked) {
        throw new \DomainException($part);
      }
      $color = $color ?: $picked;
      $run = [$number];
      if (preg_match('/^(.*?)(\d{1,9}) ?(?:to|\.\.) ?(?:\1)?(\d{1,9})$/iuD', $number, $match)) {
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
      array_push($bands, ...array_map(fn (string $number) => trim("$color $number"), $run));
      if (count($bands) > self::MAX) {
        throw new \RangeException();
      }
    }
    return $bands;
  }

  /**
   * Split a band into its color and its number.
   *
   * @return string[]
   *   The color as it is written in the settings, and the number. Either can be
   *   empty. A band with two colors in it is all number, because it isn't known
   *   which one counts.
   */
  public static function split(string $band, array $colors): array {
    $band = $number = self::tidy($band);
    $found = [];
    // Look for "light blue" before "blue".
    usort($colors, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
    foreach ($colors as $color) {
      $pattern = '/(?<!\pL)' . str_replace(' ', ' ?', preg_quote($color, '/')) . '(?!\pL)/iu';
      $rest = (string) preg_replace($pattern, ' ', $number, -1, $count);
      if ($count) {
        $found[] = $color;
        $number = $rest;
      }
    }
    return count($found) === 1 ? [$found[0], trim(self::tidy($number), ' -')] : ['', $band];
  }

  /**
   * Write a band with its color first, as it is written in the settings.
   */
  public static function format(string $band, array $colors): string {
    return trim(implode(' ', self::split($band, $colors)));
  }

  /**
   * Get the form of a band used to compare it, which ignores case and spaces.
   */
  public static function key(string $band, array $colors): string {
    [$color, $number] = self::split($band, $colors);
    return mb_strtolower("$color|" . str_replace(' ', '', $number));
  }

  /**
   * Turn any white space into single spaces.
   */
  protected static function tidy(string $text): string {
    return trim((string) preg_replace('/\s+/u', ' ', $text));
  }

}
