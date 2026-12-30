<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\Asset\AssetType;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\farm_entity\Attribute\AssetType;
use Drupal\farm_entity\Plugin\Asset\AssetType\FarmAssetType;

/**
 * Provides the egg batch asset type.
 *
 * A batch is a number of eggs of one breed, from one flock, set on one day. The
 * flock is its parent, and the batch is the parent of what hatches from it. It
 * is archived when its hatch is finished.
 */
#[AssetType(
  id: 'egg_batch',
  label: new TranslatableMarkup('Egg batch'),
)]
class EggBatch extends FarmAssetType {

  /**
   * {@inheritdoc}
   */
  public function buildFieldDefinitions() {
    $fields = parent::buildFieldDefinitions();
    $fields['egg_breed'] = $this->farmFieldFactory->bundleFieldDefinition([
      'type' => 'entity_reference',
      'label' => $this->t('Breed'),
      'description' => $this->t('The breed of the eggs, or a name for the mix when it is not known.'),
      'target_type' => 'taxonomy_term',
      'target_bundle' => 'animal_type',
      'auto_create' => TRUE,
      'required' => TRUE,
      'weight' => [
        'form' => -90,
        'view' => -50,
      ],
    ]);
    return $fields;
  }

}
