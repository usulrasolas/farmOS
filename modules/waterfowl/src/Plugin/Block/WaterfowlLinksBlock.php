<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\farm_waterfowl\HatchReminders;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Links to the waterfowl forms and pages, with what is used most first.
 *
 * Reminders of lockdown and the hatch are above them.
 */
#[Block(
  id: 'farm_waterfowl_links',
  admin_label: new TranslatableMarkup('Waterfowl links'),
)]
class WaterfowlLinksBlock extends BlockBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected RouteProviderInterface $routeProvider,
    protected HatchReminders $hatchReminders,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get('router.route_provider'), $container->get(HatchReminders::class));
  }

  /**
   * {@inheritdoc}
   */
  public function build() {
    $links = [
      'farm.quick.daily_round' => $this->t('Daily round'),
      'farm.quick.sales' => $this->t('Sales'),
      'farm.quick.purchases' => $this->t('Purchases'),
      'farm.quick.incubation' => $this->t('Incubation'),
      'farm.quick.birds' => $this->t('Birds'),
      'farm.quick.move' => $this->t('Move'),
      'farm.quick.band_check' => $this->t('Band check'),
      'farm.quick.medicine' => $this->t('Medicine'),
      'farm.quick.flocks' => $this->t('Flocks'),
      'farm_waterfowl.reports' => $this->t('Flock reports'),
      'farm_waterfowl.hatches' => $this->t('Hatch results'),
    ];
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['waterfowl-links']],
      '#attached' => ['library' => ['farm_waterfowl/links']],
    ];
    if ($reminders = $this->hatchReminders->build()) {
      $build['reminders'] = [
        '#theme' => 'item_list',
        '#items' => $reminders,
        '#attributes' => ['class' => ['waterfowl-links__reminders']],
      ];
    }
    // The reminders change with the day, also when nothing is saved.
    $cache = (new CacheableMetadata())->setCacheMaxAge(0);
    // A quick form that was turned off has no route.
    $routes = $this->routeProvider->getRoutesByNames(array_keys($links));
    foreach (array_intersect_key($links, $routes) as $route => $title) {
      $url = Url::fromRoute($route);
      $access = $url->access(NULL, TRUE);
      $cache->addCacheableDependency($access);
      if ($access->isAllowed()) {
        $name = str_replace('_', '-', substr($route, strrpos($route, '.') + 1));
        $build[$name] = [
          '#type' => 'link',
          '#title' => $title,
          '#url' => $url,
          '#attributes' => ['class' => ['waterfowl-links__link', "waterfowl-links__link--$name"]],
        ];
      }
    }
    $cache->applyTo($build);
    return $build;
  }

}
