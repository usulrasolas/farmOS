<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\farm_waterfowl\Controller\OverviewController;
use Drupal\farm_waterfowl\Form\NightForm;
use Drupal\farm_waterfowl\HatchReminders;
use Drupal\farm_waterfowl\Night;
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
    protected Night $night,
    protected HatchReminders $hatchReminders,
    protected FormBuilderInterface $formBuilder,
    protected AccountInterface $currentUser,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get('router.route_provider'), $container->get(Reminders::class), $container->get(Night::class), $container->get(HatchReminders::class), $container->get('form_builder'), $container->get('current_user'));
  }

  /**
   * Build the links that the user may open.
   *
   * @param array $links
   *   The titles, keyed by route.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   Collects what the access depends on.
   *
   * @return array
   *   The links, keyed by the end of the route.
   */
  protected function links(array $links, CacheableMetadata $cache): array {
    $build = [];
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
    return $build;
  }

  /**
   * Build the button for the evening, or say who shut the birds in.
   */
  protected function night(): array {
    $night = $this->night->read();
    if (!$night || !$night['soon'] || !$this->currentUser->hasPermission('create observation log')) {
      return [];
    }
    if (!$night['log']) {
      return $this->formBuilder->getForm(NightForm::class);
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => ['class' => ['waterfowl-links__night']],
      '#value' => $this->t('Shut in at @time by @name.', [
        '@time' => date('g:i A', (int) $night['log']->get('timestamp')->value),
        '@name' => (string) $night['log']->getOwner()?->getDisplayName(),
      ]),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function build() {
    // The reminders change with the day, also when nothing is saved.
    $cache = (new CacheableMetadata())->setCacheMaxAge(0);
    $first = $this->links(['farm.quick.daily_round' => $this->t('Daily round')], $cache);
    foreach ($first as &$link) {
      $link['#attributes']['class'][] = 'waterfowl-links__link--wide';
    }
    unset($link);
    $often = $this->links([
      'farm.quick.sales' => $this->t('Sales'),
      'farm.quick.purchases' => $this->t('Purchases'),
      'farm.quick.incubation' => $this->t('Incubation'),
      'farm.quick.birds' => $this->t('Birds'),
      'farm.quick.medicine' => $this->t('Medicine'),
      'farm_waterfowl.for_sale' => $this->t('For sale'),
    ], $cache);
    $rarely = $this->links([
      'farm.quick.move' => $this->t('Move'),
      'farm.quick.band_check' => $this->t('Band check'),
      'farm.quick.flocks' => $this->t('Flocks'),
      'farm_waterfowl.reports' => $this->t('Flock reports'),
      'farm_waterfowl.hatches' => $this->t('Hatch results'),
      'farm_waterfowl.plan' => $this->t('Plan a hatch'),
    ], $cache);
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['waterfowl-links']],
      '#attached' => ['library' => ['farm_waterfowl/links']],
    ];
    $build += $first;
    $build += $this->reminderLists($this->reminders->build(FALSE), 'waterfowl-links__reminders');
    if ($night = $this->night()) {
      $build['night'] = $night;
    }
    $build += $often;
    if ($eggs = $this->hatchReminders->countdown()) {
      $build['eggs'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['waterfowl-links__eggs'], 'role' => 'group', 'aria-label' => $this->t('Days to the hatch')],
      ] + $eggs;
    }
    if ($rarely) {
      $build['more'] = [
        '#type' => 'details',
        '#title' => $this->t('More'),
        '#attributes' => ['class' => ['waterfowl-links__more']],
        'links' => ['#type' => 'container', '#attributes' => ['class' => ['waterfowl-links__fold']]] + $rarely,
      ];
    }
    if (Url::fromRoute('farm_waterfowl.band')->access()) {
      $build['band'] = OverviewController::bandForm();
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
