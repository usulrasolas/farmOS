/**
 * @file
 * Fills in the breed that was last set from the chosen flock.
 */
(function (Drupal, drupalSettings, once) {

  'use strict';

  Drupal.behaviors.farmWaterfowlIncubation = {
    attach(context) {
      once('incubation-breed', 'select[name="set[flock]"], select[name="brood[flock]"]', context).forEach((flock) => {
        const breed = flock.form.elements[flock.name.replace('flock', 'breed')];
        let filledIn = '';
        const fillIn = () => {
          if (breed.value === filledIn) {
            filledIn = drupalSettings.farmWaterfowl.lastBreeds[flock.value] ?? '';
            breed.value = filledIn;
          }
        };
        // This runs before the form's own listener, so the draft has the breed.
        flock.addEventListener('input', fillIn);
        flock.addEventListener('change', fillIn);
      });
    },
  };

})(Drupal, drupalSettings, once);
