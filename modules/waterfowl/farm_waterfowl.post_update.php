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

/**
 * Replace the one feed of each feeding group with a list to pick from.
 */
function farm_waterfowl_post_update_feed_list() {
  $config = \Drupal::configFactory()->getEditable('farm_waterfowl.settings');
  if ($config->get('feeds') !== NULL) {
    return;
  }
  $feeds = ['Waterfowl', 'All-Flock', 'Feather-Fixer', 'Scratch', 'Fancy-Scratch'];
  $groups = [];
  foreach ($config->get('feed_groups') ?? [] as $group) {
    if ($group['feed'] !== '' && !in_array(mb_strtolower($group['feed']), array_map(mb_strtolower(...), $feeds), TRUE)) {
      $feeds[] = $group['feed'];
    }
    unset($group['feed']);
    // Flocks that had a group for each of two feeds now need only one.
    $groups[json_encode($group)] = $group;
  }
  $config->set('feeds', $feeds)->set('feed_groups', array_values($groups))->save();
}
