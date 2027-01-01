<?php

/**
 * @file
 * Post update hooks for the Waterfowl module.
 */

declare(strict_types=1);

use Drupal\farm_waterfowl\BandList;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\Places;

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

  // What these settings were when this was added. Later ones don't matter here.
  $defaults = [
    'breeds' => [
      ['name' => 'Call duck', 'candle' => 7, 'lockdown' => 25, 'hatch' => 28, 'early' => 2],
      ['name' => 'Mixed farm duck', 'candle' => 7, 'lockdown' => 25, 'hatch' => 28, 'early' => 0],
      ['name' => 'Golden 300', 'candle' => 7, 'lockdown' => 25, 'hatch' => 28, 'early' => 0],
      ['name' => 'Rouen', 'candle' => 7, 'lockdown' => 25, 'hatch' => 28, 'early' => 0],
      ['name' => 'Runner', 'candle' => 7, 'lockdown' => 25, 'hatch' => 28, 'early' => 0],
      ['name' => 'Swedish', 'candle' => 7, 'lockdown' => 25, 'hatch' => 28, 'early' => 0],
      ['name' => 'White Layer', 'candle' => 7, 'lockdown' => 25, 'hatch' => 28, 'early' => 0],
      ['name' => 'Toulouse goose', 'candle' => 7, 'lockdown' => 27, 'hatch' => 30, 'early' => 2],
      ['name' => 'Dewlap Toulouse goose', 'candle' => 7, 'lockdown' => 27, 'hatch' => 30, 'early' => 2],
    ],
    'incubators' => [],
  ];
  $config = \Drupal::configFactory()->getEditable('farm_waterfowl.settings');
  foreach (['breeds', 'incubators'] as $key) {
    if ($config->get($key) === NULL) {
      $config->set($key, $defaults[$key]);
    }
  }
  $config->save();

  // Add the new types, and then the fields that their plugins define.
  $types = [
    'asset' => [
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => [
        'enforced' => [
          'module' => ['farm_waterfowl'],
        ],
      ],
      'id' => 'egg_batch',
      'label' => 'Egg batch',
      'description' => '',
      'new_revision' => TRUE,
    ],
    'log' => [
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => [
        'module' => ['farm_log'],
        'enforced' => [
          'module' => ['farm_waterfowl'],
        ],
      ],
      'id' => 'incubation',
      'label' => 'Incubation',
      'description' => '',
      'name_pattern' => 'Incubation log [log:id]',
      'workflow' => 'farm_log_workflow',
      'new_revision' => TRUE,
    ],
  ];
  foreach ($types as $entity_type => $values) {
    $storage = \Drupal::entityTypeManager()->getStorage("{$entity_type}_type");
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
  $config = \Drupal::configFactory()->getEditable('farm_waterfowl.settings');
  foreach (['band_weeks' => 9, 'band_again_days' => 7, 'count_error' => 2] as $key => $value) {
    if ($config->get($key) === NULL) {
      $config->set($key, $value);
    }
  }
  $config->save();

  // The step of an incubation log has new options.
  $fields = \Drupal::service('entity_field.manager');
  $fields->clearCachedFieldDefinitions();
  $step = $fields->getFieldStorageDefinitions('log')['incubation_step'];
  \Drupal::entityDefinitionUpdateManager()->updateFieldStorageDefinition($step);
}

/**
 * Add the band colors, and write bands that have one with the color first.
 *
 * The name of this hook makes it run after the ones that install animals.
 */
function farm_waterfowl_post_update_split_band_colors() {
  $config = \Drupal::configFactory()->getEditable('farm_waterfowl.settings');
  if ($config->get('band_colors') === NULL) {
    $config->set('band_colors', [
      'Red',
      'Orange',
      'Yellow',
      'Green',
      'Light green',
      'Blue',
      'Light blue',
      'Teal',
      'Purple',
      'Pink',
      'White',
      'Black',
      'Gray',
      'Brown',
      'Silver',
      'Gold',
      'Copper',
    ])->save();
  }
  $colors = $config->get('band_colors');

  $storage = \Drupal::entityTypeManager()->getStorage('asset');
  $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'animal')->sort('id')->execute();
  $first = [];
  $repeated = [];
  foreach ($storage->loadMultiple($ids) as $bird) {
    $band = BirdRegister::band($bird);
    if ($band === NULL) {
      continue;
    }
    // Two birds that turn out to have the same band are left for the user.
    if (!$bird->get('archived')->value) {
      $same = $first[BandList::key($band, $colors)] ?? NULL;
      if ($same !== NULL) {
        $repeated[] = "$same and {$bird->label()}";
        continue;
      }
    }
    $new = BandList::format($band, $colors);
    if ($new !== $band) {
      $tags = $bird->get('id_tag')->getValue();
      foreach ($tags as $delta => $tag) {
        if (trim($tag['id']) === $band) {
          $tags[$delta]['id'] = $new;
        }
      }
      $bird->set('id_tag', $tags);
      if (str_ends_with($bird->label(), " $band")) {
        $bird->set('name', substr($bird->label(), 0, -strlen($band)) . $new);
      }
      $bird->save();
    }
    if (!$bird->get('archived')->value) {
      $first[BandList::key($band, $colors)] = $bird->label();
    }
  }
  return $repeated ? 'These birds have the same band, so change one of each: ' . implode('; ', $repeated) : NULL;
}

/**
 * Add how many days before the hatch day to start watching for each breed.
 */
function farm_waterfowl_post_update_watch_for_hatch() {
  $config = \Drupal::configFactory()->getEditable('farm_waterfowl.settings');
  $breeds = $config->get('breeds') ?? [];
  foreach ($breeds as &$breed) {
    $days = preg_match('/^call duck$|goose|geese/i', $breed['name']) ? 2 : 0;
    // Watching doesn't start before the eggs are in the hatcher.
    $breed['early'] ??= max(0, min($days, $breed['hatch'] - $breed['lockdown']));
  }
  $config->set('breeds', $breeds)->save();
}

/**
 * Install what medicine and holds need.
 */
function farm_waterfowl_post_update_medicine() {
  \Drupal::service('module_installer')->install(['farm_medical']);
  $fields = \Drupal::service('entity_field.manager');
  $fields->clearCachedFieldDefinitions();
  $manager = \Drupal::entityDefinitionUpdateManager();
  foreach ($fields->getFieldStorageDefinitions('log') as $name => $definition) {
    if (str_starts_with($name, 'hold_') && !$manager->getFieldStorageDefinition($name, 'log')) {
      $manager->installFieldStorageDefinition($name, 'log', 'farm_waterfowl', $definition);
    }
  }
}

/**
 * Install what sales need.
 */
function farm_waterfowl_post_update_sales() {
  $config = \Drupal::configFactory()->getEditable('farm_waterfowl.settings');
  if ($config->get('egg_keep_days') === NULL) {
    $config->set('egg_keep_days', 45)->save();
  }
  $storage = \Drupal::entityTypeManager()->getStorage('log_type');
  $values = [
    'langcode' => 'en',
    'status' => TRUE,
    'dependencies' => [
      'module' => ['farm_log'],
      'enforced' => [
        'module' => ['farm_waterfowl'],
      ],
    ],
    'id' => 'waterfowl_sale',
    'label' => 'Sale',
    'description' => '',
    'name_pattern' => 'Sale [log:id]',
    'workflow' => 'farm_log_workflow',
    'new_revision' => TRUE,
  ];
  if (!$storage->load($values['id'])) {
    $storage->create($values)->save();
    \Drupal::service('entity.bundle_plugin_installer')->installBundles(\Drupal::entityTypeManager()->getDefinition('log'), ['farm_waterfowl']);
  }
}

/**
 * Install what purchases need.
 */
function farm_waterfowl_post_update_purchases() {
  $storage = \Drupal::entityTypeManager()->getStorage('log_type');
  $values = [
    'langcode' => 'en',
    'status' => TRUE,
    'dependencies' => [
      'module' => ['farm_log'],
      'enforced' => [
        'module' => ['farm_waterfowl'],
      ],
    ],
    'id' => 'waterfowl_purchase',
    'label' => 'Purchase',
    'description' => '',
    'name_pattern' => 'Purchase [log:id]',
    'workflow' => 'farm_log_workflow',
    'new_revision' => TRUE,
  ];
  if (!$storage->load($values['id'])) {
    $storage->create($values)->save();
    \Drupal::service('entity.bundle_plugin_installer')->installBundles(\Drupal::entityTypeManager()->getDefinition('log'), ['farm_waterfowl']);
  }
}

/**
 * Set how many days of head counts are averaged.
 */
function farm_waterfowl_post_update_running_average() {
  $config = \Drupal::configFactory()->getEditable('farm_waterfowl.settings');
  if ($config->get('count_days') === NULL) {
    $config->set('count_days', 5)->save();
  }
}

/**
 * Install what moving flocks and birds needs.
 */
function farm_waterfowl_post_update_flock_homes() {
  \Drupal::service('module_installer')->install(['farm_structure']);
  $fields = \Drupal::service('entity_field.manager');
  $fields->clearCachedFieldDefinitions();
  $manager = \Drupal::entityDefinitionUpdateManager();
  if (!$manager->getFieldStorageDefinition(Places::HOME, 'asset')) {
    $manager->installFieldStorageDefinition(Places::HOME, 'asset', 'farm_waterfowl', $fields->getFieldStorageDefinitions('asset')[Places::HOME]);
  }
}

/**
 * Add the cause of a loss.
 */
function farm_waterfowl_post_update_loss_cause() {
  $fields = \Drupal::service('entity_field.manager');
  $fields->clearCachedFieldDefinitions();
  $manager = \Drupal::entityDefinitionUpdateManager();
  if (!$manager->getFieldStorageDefinition(BirdRecorder::CAUSE, 'log')) {
    $manager->installFieldStorageDefinition(BirdRecorder::CAUSE, 'log', 'farm_waterfowl', $fields->getFieldStorageDefinitions('log')[BirdRecorder::CAUSE]);
  }
}

/**
 * Add the role that sees sales and spending.
 */
function farm_waterfowl_post_update_money_role() {
  $storage = \Drupal::entityTypeManager()->getStorage('user_role');
  $values = [
    'langcode' => 'en',
    'status' => TRUE,
    'dependencies' => [
      'enforced' => [
        'module' => ['farm_waterfowl'],
      ],
    ],
    'id' => 'waterfowl_money',
    'label' => 'Sees sales and spending',
    'weight' => 5,
    'is_admin' => FALSE,
    'permissions' => ['see waterfowl money'],
  ];
  if (!$storage->load($values['id'])) {
    $storage->create($values)->save();
  }
  return 'Only managers see sales, purchases and prices now. Give others the role "Sees sales and spending" to let them see and enter these.';
}

/**
 * Keep dollars, pounds and the dashboard after a login, which are settings now.
 */
function farm_waterfowl_post_update_units() {
  $config = \Drupal::configFactory()->getEditable('farm_waterfowl.settings');
  foreach (['currency' => 'USD', 'currency_symbol' => '$', 'weight_unit' => 'lb', 'login_dashboard' => TRUE] as $key => $value) {
    if ($config->get($key) === NULL) {
      $config->set($key, $value);
    }
  }
  $config->save();
}
