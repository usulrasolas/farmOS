<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\Log\LogType;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\farm_entity\Attribute\LogType;
use Drupal\farm_entity\Plugin\Log\LogType\FarmLogType;
use Drupal\farm_waterfowl\Purchases;

/**
 * Provides the purchase log type.
 *
 * The farmOS Ledger module has a log type with the ID "purchase". This one has
 * another ID, and so do its fields, so that both can be installed.
 */
#[LogType(
  id: 'waterfowl_purchase',
  label: new TranslatableMarkup('Purchase'),
)]
class WaterfowlPurchase extends FarmLogType {

  /**
   * {@inheritdoc}
   */
  public function buildFieldDefinitions() {
    $fields = parent::buildFieldDefinitions();
    $fields['purchase_kind'] = $this->farmFieldFactory->bundleFieldDefinition([
      'type' => 'list_string',
      'label' => $this->t('Kind of purchase'),
      'allowed_values' => Purchases::kinds(),
      'required' => TRUE,
      'weight' => [
        'form' => -90,
        'view' => -50,
      ],
    ]);
    $fields['purchase_item'] = $this->farmFieldFactory->bundleFieldDefinition([
      'type' => 'string',
      'label' => $this->t('What was bought'),
      'required' => TRUE,
      'weight' => [
        'form' => -85,
        'view' => -45,
      ],
    ]);
    $fields['purchase_from'] = $this->farmFieldFactory->bundleFieldDefinition([
      'type' => 'string',
      'label' => $this->t('Bought from'),
      'weight' => [
        'form' => -80,
        'view' => -40,
      ],
    ]);
    return $fields;
  }

}
