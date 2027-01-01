<?php

declare(strict_types=1);

namespace Drupal\duckduckos\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Security\Attribute\TrustedCallback;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\duckduckos\Controller\HomeScreenController;

/**
 * Adds the DuckDuckOS look to pages. Nothing here changes what is saved.
 */
class DuckDuckOsHooks {

  use StringTranslationTrait;

  public function __construct(
    protected RouteMatchInterface $routeMatch,
    protected ConfigFactoryInterface $configFactory,
    protected ModuleExtensionList $moduleList,
  ) {}

  /**
   * Implements hook_rebuild().
   *
   * The theme keeps the address of the logo, which has the folder of this
   * module in it. So the address is corrected if the module was moved. Another
   * logo is left alone.
   */
  #[Hook('rebuild')]
  public function rebuild(): void {
    $end = 'duckduckos/images/logo.svg';
    $logo = $this->moduleList->getPath('duckduckos') . '/images/logo.svg';
    $config = $this->configFactory->getEditable('gin.settings');
    foreach (['logo.path', 'favicon.path'] as $key) {
      $path = (string) $config->get($key);
      if ($path !== $logo && str_ends_with($path, $end)) {
        $config->set($key, $logo)->save();
      }
    }
  }

  /**
   * Implements hook_page_attachments().
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $attachments['#attached']['library'][] = 'duckduckos/theme';
    // What a phone needs to put the site on its home screen.
    $attachments['#attached']['html_head_link'][] = [['rel' => 'manifest', 'href' => Url::fromRoute('duckduckos.manifest')->toString()]];
    $attachments['#attached']['html_head_link'][] = [['rel' => 'apple-touch-icon', 'href' => HomeScreenController::icon('icon-180.png')]];
    foreach (['apple-mobile-web-app-capable' => 'yes', 'mobile-web-app-capable' => 'yes', 'theme-color' => '#2E2148'] as $name => $content) {
      $attachments['#attached']['html_head'][] = [
        ['#tag' => 'meta', '#attributes' => ['name' => $name, 'content' => $content]],
        "duckduckos_$name",
      ];
    }
  }

  /**
   * Implements hook_page_attachments_alter().
   *
   * Gives the browser tab icon an address that changes with the logo.
   */
  #[Hook('page_attachments_alter')]
  public function pageAttachmentsAlter(array &$attachments): void {
    if (empty($attachments['#attached']['html_head_link'])) {
      return;
    }
    foreach ($attachments['#attached']['html_head_link'] as &$link) {
      if (($link[0]['rel'] ?? '') === 'icon' && str_ends_with($link[0]['href'], 'duckduckos/images/logo.svg')) {
        $link[0]['href'] .= '?v=' . substr(md5_file(dirname(__DIR__, 2) . '/images/logo.svg'), 0, 8);
        $link[0]['type'] = 'image/svg+xml';
      }
    }
  }

  /**
   * Implements hook_library_info_alter().
   *
   * The version follows the stylesheets, so that a browser fetches them again
   * when they change.
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    if ($extension === 'duckduckos') {
      $css = dirname(__DIR__, 2) . '/css/';
      $libraries['theme']['version'] = substr(md5(file_get_contents($css . 'theme.css') . file_get_contents($css . 'icons.css')), 0, 8);
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for html.
   */
  #[Hook('preprocess_html')]
  public function preprocessHtml(array &$variables): void {
    $route = (string) $this->routeMatch->getRouteName();
    if (str_starts_with($route, 'farm.quick.')) {
      $variables['attributes']['class'][] = 'ddo-page';
      $variables['attributes']['class'][] = 'ddo-page-' . str_replace('_', '-', substr($route, strlen('farm.quick.')));
    }
    elseif (in_array($route, [
      'farm_waterfowl.reports',
      'farm_waterfowl.hatches',
      'farm_waterfowl.band',
      'farm_waterfowl.pairs',
      'farm_waterfowl.money',
      'farm_waterfowl.for_sale',
      'farm_waterfowl.plan',
      'farm_waterfowl.predators',
      'farm_waterfowl.card',
    ], TRUE)) {
      $variables['attributes']['class'][] = 'ddo-page';
      $variables['attributes']['class'][] = 'ddo-page-reports';
    }
  }

  /**
   * Implements hook_form_alter().
   *
   * Marks each flock of the daily round with the kind of bird, going by its
   * name, so that the stylesheet can put an icon beside it.
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    if (!in_array('daily-round', $form['#attributes']['class'] ?? [], TRUE) || empty($form['flocks'])) {
      return;
    }
    foreach ($form['flocks'] as $key => &$card) {
      if (is_int($key) && isset($card['#title'])) {
        $name = (string) $card['#title'];
        $kind = match (TRUE) {
          (bool) preg_match('/\b(goose|geese)\b/i', $name) => 'goose',
          (bool) preg_match('/\bcall\b/i', $name) => 'call',
          default => 'runner',
        };
        $card['#attributes']['class'][] = 'ddo-' . $kind;
      }
    }
  }

  /**
   * Implements hook_block_view_BASE_BLOCK_ID_alter().
   */
  #[Hook('block_view_farm_powered_by_block_alter')]
  public function poweredByAlter(array &$build): void {
    $build['#pre_render'][] = [self::class, 'preRenderPoweredBy'];
  }

  /**
   * Credit farmOS in the footer in the wording its trademark rules allow.
   */
  #[TrustedCallback]
  public static function preRenderPoweredBy(array $build): array {
    $build['content'] = [
      '#markup' => '<span>' . t('DuckDuckOS, derived from <a href=":url">farmOS</a>', [':url' => 'https://farmOS.org']) . '</span>',
    ];
    return $build;
  }

}
