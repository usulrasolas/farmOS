<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\EventSubscriber;

use Drupal\farm_map\Event\MapRenderEvent;
use Drupal\farm_waterfowl\AirPhotos;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Puts the air photos of the farm on every map.
 */
class AirPhotoSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected AirPhotos $airPhotos,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      MapRenderEvent::EVENT_NAME => 'onMapRender',
    ];
  }

  /**
   * Add the layers to a map.
   */
  public function onMapRender(MapRenderEvent $event): void {
    $layers = $this->airPhotos->layers();
    if (!$layers) {
      return;
    }
    // This doesn't use $event->addBehavior(), because that stops every map from
    // loading while its map_behavior entity isn't there, as between new code
    // and its database update.
    $event->element['#attached']['library'][] = 'farm_waterfowl/air_photos';
    $event->addSettings(['behaviors' => ['air_photos' => ['layers' => $layers]]]);
  }

}
