<?php

/**
 * @file
 * Post update hooks for the Waterfowl module.
 */

declare(strict_types=1);

/**
 * Install what recording feed needs.
 */
function farm_waterfowl_post_update_feed() {
  \Drupal::service('module_installer')->install(['farm_input']);
  $config = \Drupal::configFactory()->getEditable('farm_waterfowl.settings');
  if ($config->isNew()) {
    $config->set('feed_groups', [])->save();
  }
}
