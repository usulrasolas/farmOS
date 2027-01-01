<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Tests\farm_quick\Kernel\QuickFormTestBase;
use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\log\Entity\Log;

/**
 * Base class for waterfowl kernel tests.
 */
abstract class WaterfowlTestBase extends QuickFormTestBase {

  /**
   * A valid round ID.
   */
  protected const string ROUND_ID = '0b9f3a52-6d0e-4b0c-9a51-6c1c5f0f7a01';

  /**
   * {@inheritdoc}
   */
  protected $quickFormId = 'daily_round';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_reference_validators',
    'farm_animal',
    'farm_animal_type',
    'farm_flag',
    'farm_group',
    'farm_harvest',
    'farm_id_tag',
    'farm_input',
    'farm_inventory',
    'farm_land',
    'farm_material_type',
    'farm_medical',
    'farm_observation',
    'farm_parent',
    'farm_quantity_material',
    'farm_quantity_standard',
    'farm_structure',
    'farm_unit',
    'farm_waterfowl',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig([
      'farm_animal',
      'farm_animal_type',
      'farm_flag',
      'farm_group',
      'farm_harvest',
      'farm_input',
      'farm_land',
      'farm_material_type',
      'farm_medical',
      'farm_observation',
      'farm_quantity_material',
      'farm_quantity_standard',
      'farm_structure',
      'farm_unit',
      'farm_waterfowl',
    ]);
    $this->installSchema('farm_waterfowl', ['farm_waterfowl_round']);

    // The lists of a farm that has filled in the settings.
    $breed = fn (string $name, int $lockdown, int $hatch, int $early) => ['name' => $name, 'candle' => 7, 'lockdown' => $lockdown, 'hatch' => $hatch, 'early' => $early];
    $this->config('farm_waterfowl.settings')
      ->set('feeds', ['Waterfowl', 'All-Flock', 'Feather-Fixer', 'Scratch', 'Fancy-Scratch'])
      ->set('breeds', [
        $breed('Call duck', 25, 28, 2),
        $breed('Mixed farm duck', 25, 28, 0),
        $breed('Golden 300', 25, 28, 0),
        $breed('Rouen', 25, 28, 0),
        $breed('Runner', 25, 28, 0),
        $breed('Swedish', 25, 28, 0),
        $breed('White Layer', 25, 28, 0),
        $breed('Toulouse goose', 27, 30, 2),
        $breed('Dewlap Toulouse goose', 27, 30, 2),
      ])
      ->save();
  }

  /**
   * Create a flock.
   */
  protected function createFlock(string $name, array $values = []): AssetInterface {
    $flock = Asset::create(['type' => 'group', 'name' => $name] + $values);
    $flock->save();
    return $flock;
  }

  /**
   * Create a pen.
   */
  protected function createPen(string $name): AssetInterface {
    $pen = Asset::create([
      'type' => 'land',
      'land_type' => 'other',
      'name' => $name,
      'is_location' => TRUE,
      'is_fixed' => TRUE,
    ]);
    $pen->save();
    return $pen;
  }

  /**
   * Move a flock to a pen.
   */
  protected function moveFlock(AssetInterface $flock, AssetInterface $pen): void {
    Log::create([
      'type' => 'observation',
      'status' => 'done',
      'timestamp' => \Drupal::time()->getRequestTime() - 60,
      'asset' => [$flock],
      'location' => [$pen],
      'is_movement' => TRUE,
    ])->save();
  }

  /**
   * Put a flock inside another flock.
   */
  protected function assignFlock(AssetInterface $member, AssetInterface $flock): void {
    Log::create([
      'type' => 'observation',
      'status' => 'done',
      'timestamp' => \Drupal::time()->getRequestTime() - 60,
      'asset' => [$member],
      'group' => [$flock],
      'is_group_assignment' => TRUE,
    ])->save();
  }

  /**
   * Load every log that the daily round created.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs, oldest first.
   */
  protected function roundLogs(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('log');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('quick', 'daily_round')->sort('id')->execute();
    return array_values($storage->loadMultiple($ids));
  }

  /**
   * Summarize a log's quantities as label => value and units.
   */
  protected function quantities($log): array {
    $summary = [];
    foreach ($log->get('quantity')->referencedEntities() as $quantity) {
      $summary[$quantity->get('label')->value] = $quantity->get('value')->decimal . ' ' . $quantity->get('units')->entity->label();
    }
    return $summary;
  }

}
