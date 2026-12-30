<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Hook;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\farm_field\FarmFieldFactoryInterface;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\Places;

/**
 * Field hook implementations for farm_waterfowl.
 */
class FieldHooks {

  use StringTranslationTrait;

  public function __construct(
    protected FarmFieldFactoryInterface $farmFieldFactory,
  ) {}

  /**
   * Implements hook_farm_entity_bundle_field_info().
   *
   * A flock can have a home, and a loss can have a cause.
   *
   * The other fields decide what is under hold. They show on a medical log, but
   * can only be changed on the Medicine form, which asks for a reason and keeps
   * the dates valid. The dates are text such as 2027-01-02, because a hold is
   * about days and not times.
   */
  #[Hook('farm_entity_bundle_field_info')]
  public function farmEntityBundleFieldInfo(EntityTypeInterface $entity_type, string $bundle): array {
    if ($entity_type->id() === 'asset' && $bundle === 'group') {
      $home = $this->farmFieldFactory->bundleFieldDefinition([
        'type' => 'entity_reference',
        'label' => $this->t('Home'),
        'description' => $this->t('The place where this flock lives, such as a pen.'),
        'target_type' => 'asset',
        'weight' => ['form' => 40, 'view' => -25],
      ]);
      // Only places can be picked, as for the location of a log.
      $home->setSetting('handler', 'views');
      $home->setSetting('handler_settings', [
        'view' => ['view_name' => 'farm_location_reference', 'display_name' => 'entity_reference'],
      ]);
      return [Places::HOME => $home];
    }
    if ($entity_type->id() === 'log' && $bundle === 'observation') {
      return [
        BirdRecorder::CAUSE => $this->farmFieldFactory->bundleFieldDefinition([
          'type' => 'list_string',
          'label' => $this->t('Cause of the loss'),
          'allowed_values' => BirdRecorder::causes(),
          'weight' => ['form' => 45, 'view' => 45],
        ]),
      ];
    }
    if ($entity_type->id() !== 'log' || $bundle !== 'medical') {
      return [];
    }
    $fields = [
      'hold_dose' => ['string', $this->t('Dose')],
      'hold_last_dose' => ['string', $this->t('Day of the last dose')],
      'hold_egg_days' => ['integer', $this->t('Days to wait for eggs')],
      'hold_bird_days' => ['integer', $this->t('Days to wait for birds')],
      'hold_days_from' => ['list_string', $this->t('Who set the days to wait')],
      'hold_cleared' => ['string', $this->t('Day the hold was cleared')],
    ];
    $definitions = [];
    foreach (array_keys($fields) as $weight => $name) {
      [$type, $label] = $fields[$name];
      $definitions[$name] = $this->farmFieldFactory->bundleFieldDefinition([
        'type' => $type,
        'label' => $label,
        'hidden' => 'form',
        'weight' => ['view' => $weight - 30],
      ] + ($type === 'list_string' ? [
        'allowed_values' => [
          'label' => $this->t('Product label'),
          'vet' => $this->t('Vet'),
        ],
      ] : []));
    }
    return $definitions;
  }

}
