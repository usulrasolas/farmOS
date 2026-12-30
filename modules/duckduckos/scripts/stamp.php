<?php

/**
 * @file
 * Puts each image's content hash in the address the stylesheets use for it.
 *
 * Browsers keep images for a year, so a changed file needs a new address. Run
 * this after changing anything in icons/, images/ or fonts/:
 *
 *     php scripts/stamp.php
 */

declare(strict_types=1);

foreach (glob(dirname(__DIR__) . '/css/*.css') as $sheet) {
  $css = preg_replace_callback(
    '/url\("\.\.\/([^"?]+)(\?v=[0-9a-f]+)?"\)/',
    fn (array $m): string => sprintf('url("../%s?v=%s")', $m[1], substr(md5_file(dirname(__DIR__) . '/' . $m[1]), 0, 8)),
    file_get_contents($sheet),
  );
  file_put_contents($sheet, $css);
}
