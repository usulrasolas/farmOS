<?php

/**
 * @file
 * Post update hooks for the Waterfowl module.
 */

declare(strict_types=1);

use Drupal\Component\Serialization\Yaml;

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

/**
 * Install what incubation needs.
 */
function farm_waterfowl_post_update_incubation() {
  \Drupal::service('module_installer')->install(['farm_animal', 'farm_inventory', 'farm_parent']);

  // Read the new settings from the module, so that they are listed once.
  $path = \Drupal::service('extension.list.module')->getPath('farm_waterfowl') . '/config/install';
  $defaults = Yaml::decode((string) file_get_contents("$path/farm_waterfowl.settings.yml"));
  $config = \Drupal::configFactory()->getEditable('farm_waterfowl.settings');
  foreach (['breeds', 'incubators'] as $key) {
    if ($config->get($key) === NULL) {
      $config->set($key, $defaults[$key]);
    }
  }
  $config->save();

  // Add the new types, and then the fields that their plugins define.
  foreach (['asset' => 'asset.type.egg_batch', 'log' => 'log.type.incubation'] as $entity_type => $name) {
    $storage = \Drupal::entityTypeManager()->getStorage("{$entity_type}_type");
    $values = Yaml::decode((string) file_get_contents("$path/$name.yml"));
    if (!$storage->load($values['id'])) {
      $storage->create($values)->save();
      \Drupal::service('entity.bundle_plugin_installer')->installBundles(\Drupal::entityTypeManager()->getDefinition($entity_type), ['farm_waterfowl']);
    }
  }
}

/**
 * Install what banding needs.
 */
function farm_waterfowl_post_update_banding() {
  \Drupal::service('module_installer')->install(['farm_id_tag']);
  $path = \Drupal::service('extension.list.module')->getPath('farm_waterfowl') . '/config/install';
  $defaults = Yaml::decode((string) file_get_contents("$path/farm_waterfowl.settings.yml"));
  $config = \Drupal::configFactory()->getEditable('farm_waterfowl.settings');
  foreach (['band_weeks', 'band_again_days', 'count_error'] as $key) {
    if ($config->get($key) === NULL) {
      $config->set($key, $defaults[$key]);
    }
  }
  $config->save();

  // The step of an incubation log has new options.
  $fields = \Drupal::service('entity_field.manager');
  $fields->clearCachedFieldDefinitions();
  $step = $fields->getFieldStorageDefinitions('log')['incubation_step'];
  \Drupal::entityDefinitionUpdateManager()->updateFieldStorageDefinition($step);
}
