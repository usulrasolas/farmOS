<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\Markup;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\BandLookup;
use Drupal\farm_waterfowl\EggArt;
use Drupal\farm_waterfowl\Form\PhotoForm;
use Drupal\farm_waterfowl\Photos;

/**
 * Shows a trading card of a bird, to print.
 */
class CardController extends ControllerBase {

  public function __construct(
    protected BandLookup $lookup,
    protected Photos $photos,
  ) {}

  /**
   * Show the card, and add a photo to it.
   */
  public function card(AssetInterface $asset): array {
    $about = $this->lookup->about($asset);
    $hatched = (int) $asset->get('birthdate')->value;
    $photo = $this->photos->newest($asset);
    $facts = array_filter([
      (string) $this->t('Breed') => $about['breed'],
      (string) $this->t('Hatched') => $hatched ? date('F j, Y', $hatched) : '',
      (string) $this->t('Parents') => implode(' × ', array_map(fn (AssetInterface $parent) => $parent->label(), $about['parents'])),
    ], fn (string $fact) => $fact !== '');
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['bird-card-page']],
      '#attached' => ['library' => ['farm_waterfowl/card']],
      '#cache' => ['max-age' => 0],
      'card' => [
        '#type' => 'inline_template',
        '#template' => <<<'TWIG'
          <article class="bird-card">
            <h2>{{ name }}</h2>
            {% if photo %}<img class="bird-card__photo" src="{{ photo }}" alt="{{ 'Photo of @bird'|t({'@bird': name}) }}">{% else %}<div class="bird-card__photo">{{ egg }}</div>{% endif %}
            <dl>{% for title, fact in facts %}<div><dt>{{ title }}</dt><dd>{{ fact }}</dd></div>{% endfor %}</dl>
            <p>{{ site }}</p>
          </article>
          TWIG,
        '#context' => [
          'name' => $asset->label(),
          'photo' => $photo?->createFileUrl(),
          'egg' => Markup::create(EggArt::svg(0)),
          'facts' => $facts,
          'site' => $this->config('system.site')->get('name'),
        ],
      ],
      'tools' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bird-card-page__tools']],
        'photo' => $asset->access('update') ? $this->formBuilder()->getForm(PhotoForm::class, $asset) : [],
        'print' => [
          '#type' => 'inline_template',
          '#template' => '<button type="button" class="button" data-print hidden>{{ print }}</button>',
          '#context' => ['print' => $this->t('Print')],
        ],
        'record' => [
          '#type' => 'link',
          '#title' => $this->t('Open the full record'),
          '#url' => $asset->toUrl(),
        ],
      ],
    ];
  }

}
