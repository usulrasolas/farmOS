<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\Log\LogType;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\farm_entity\Attribute\LogType;
use Drupal\farm_entity\Plugin\Log\LogType\FarmLogType;

/**
 * Provides the incubation log type.
 */
#[LogType(
  id: 'incubation',
  label: new TranslatableMarkup('Incubation'),
)]
class Incubation extends FarmLogType {

  /**
   * {@inheritdoc}
   */
  public function buildFieldDefinitions() {
    $fields = parent::buildFieldDefinitions();
    $fields['incubation_step'] = $this->farmFieldFactory->bundleFieldDefinition([
      'type' => 'list_string',
      'label' => $this->t('Step'),
      'allowed_values' => [
        'set' => $this->t('Eggs set'),
        'candle' => $this->t('Candling'),
        'lockdown' => $this->t('Move to hatcher'),
        'hatch' => $this->t('Hatch'),
        'brooder' => $this->t('Move to brooder'),
        'outside' => $this->t('Move outside'),
        'band' => $this->t('Banding'),
      ],
      'required' => TRUE,
      'weight' => [
        'form' => -90,
        'view' => -50,
      ],
    ]);
    return $fields;
  }

}
