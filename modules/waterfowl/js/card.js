/**
 * @file
 * Prints the card of a bird.
 */
(function (Drupal, once) {

  'use strict';

  Drupal.behaviors.farmWaterfowlCard = {
    attach(context) {
      once('bird-card', '.bird-card-page [data-print]', context).forEach((button) => {
        button.hidden = false;
        button.addEventListener('click', () => window.print());
      });
    },
  };

})(Drupal, once);
