<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Traits;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Url;

/**
 * Says what to add first, where a form would otherwise leave something out.
 */
trait HintTrait {

  /**
   * Build a line of help.
   */
  protected function hint(MarkupInterface $text): array {
    return ['#markup' => '<p class="daily-round__hint">' . $text . '</p>'];
  }

  /**
   * Say that there are no flocks, with a link that comes back to this form.
   */
  protected function noFlocks(string $form_id): array {
    return $this->hint($this->t('There are no flocks yet. <a href=":url">Add your flocks</a> first, and they will show here.', [
      ':url' => Url::fromUserInput('/quick/flocks', ['query' => ['destination' => "/quick/$form_id"]])->toString(),
    ]));
  }

}
