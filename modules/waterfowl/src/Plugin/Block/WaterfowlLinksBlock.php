<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\farm_waterfowl\Controller\OverviewController;
use Drupal\farm_waterfowl\Reminders;
use Drupal\farm_waterfowl\Traits\ReminderListTrait;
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

  use ReminderListTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected RouteProviderInterface $routeProvider,
    protected Reminders $reminders,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get('router.route_provider'), $container->get(Reminders::class));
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
    $build += $this->reminderLists($this->reminders->build(FALSE), 'waterfowl-links__reminders');
    if (Url::fromRoute('farm_waterfowl.band')->access()) {
      $build['band'] = OverviewController::bandForm();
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
    // A phone shows these instead of the tables with tasks, the map and the
    // totals, which the last link brings back.
    if ($tasks = $this->reminders->comingUp()) {
      $build['tasks'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['waterfowl-links__tasks']],
        'title' => ['#type' => 'html_tag', '#tag' => 'h3', '#value' => $this->t('Late and coming up')],
      ] + $this->reminderLists($tasks, 'waterfowl-links__reminders');
    }
    // Who gets none of these links keeps the rest of the dashboard.
    if (Element::children($build)) {
      $build['everything'] = [
        '#type' => 'inline_template',
        '#template' => '<a id="everything" class="waterfowl-links__everything" href="#everything">{{ text }}</a>',
        '#context' => ['text' => $this->t('Show the map, all tasks and the totals too')],
      ];
    }
    $cache->applyTo($build);
    return $build;
  }

}
