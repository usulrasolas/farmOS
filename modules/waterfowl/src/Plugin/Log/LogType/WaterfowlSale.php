<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\Log\LogType;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\farm_entity\Attribute\LogType;
use Drupal\farm_entity\Plugin\Log\LogType\FarmLogType;

/**
 * Provides the sale log type.
 *
 * The farmOS Ledger module has a log type with the ID "sale". This one has
 * another ID, so that both can be installed.
 */
#[LogType(
  id: 'waterfowl_sale',
  label: new TranslatableMarkup('Sale'),
)]
class WaterfowlSale extends FarmLogType {

  /**
   * {@inheritdoc}
   */
  public function buildFieldDefinitions() {
    $fields = parent::buildFieldDefinitions();
    $fields['sale_item'] = $this->farmFieldFactory->bundleFieldDefinition([
      'type' => 'list_string',
      'label' => $this->t('What was sold'),
      'allowed_values' => [
        'table_eggs' => $this->t('Table eggs'),
        'hatching_eggs' => $this->t('Hatching eggs'),
        'young' => $this->t('Ducklings, goslings and others without bands'),
        'birds' => $this->t('Adult stock'),
      ],
      'required' => TRUE,
      'weight' => [
        'form' => -90,
        'view' => -50,
      ],
    ]);
    $fields['buyer'] = $this->farmFieldFactory->bundleFieldDefinition([
      'type' => 'string',
      'label' => $this->t('Buyer'),
      'weight' => [
        'form' => -80,
        'view' => -40,
      ],
    ]);
    return $fields;
  }

}
