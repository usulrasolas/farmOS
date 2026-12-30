# DuckDuckOS

A duck and goose look ("Waddle") for a waterfowl farm. It changes colors,
type, icons, the logo and the site name. It does not change forms or records.

Turn it on:

    drush en duckduckos

Turn it off, which puts the previous name, logo and dark mode setting back:

    drush pm:uninstall duckduckos

## The logo is a placeholder

A new logo is planned. Replace `images/logo.svg`, run
`php scripts/stamp.php` and rebuild the cache (`drush cr`). The side menu,
login page and browser tab all use that one file.
The name "DuckDuckOS" is text in `css/theme.css`.

## Changing an icon

Run `php scripts/stamp.php` after changing anything in `icons/`, `images/` or
`fonts/`. It puts the new content hash in each address in the stylesheets, so
browsers fetch the file again.

## On the home screen

A phone can put the site on its home screen with the DuckDuckOS icon: Share, then Add to
Home Screen on an iPhone, or Add to Home screen in the menu of Chrome. Chrome opens it
full screen only if the site uses HTTPS. Opening it without a signal isn't built, and
needs HTTPS too. If the logo changes, make the PNG files in `images/` again.

## Licenses

- Icons and logo in `icons/` and `images/`: drawn for this project, under the
  same license as farmOS (GPL-2.0-or-later).
- `fonts/fredoka-latin-600-normal.woff2`: Fredoka, SIL Open Font License 1.1
  (`fonts/OFL.txt`).

DuckDuckOS is derived from farmOS. farmOS is a trademark of its owners; see
https://farmos.org/community/trademark.
