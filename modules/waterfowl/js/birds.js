/**
 * @file
 * Finds a band on the band check, and ticks it with Enter.
 */
(function (Drupal, once) {

  'use strict';

  const key = (band) => band.toLowerCase().replace(/\s+/g, '');

  Drupal.behaviors.farmWaterfowlBandCheck = {
    attach(context) {
      once('band-check', '.band-check', context).forEach((card) => {
        const find = card.querySelector('.band-check__find');
        const other = card.querySelector('textarea[name$="[other]"]');
        const birds = Array.from(card.querySelectorAll('.band-check__birds .form-item')).map((item) => ({
          item,
          box: item.querySelector('input'),
          band: key(item.querySelector('label').textContent),
        }));
        const show = () => birds.forEach(({ item, band }) => {
          item.hidden = !band.includes(key(find.value));
        });
        find.addEventListener('input', show);
        find.addEventListener('keydown', (event) => {
          if (event.key !== 'Enter') {
            return;
          }
          // Enter would submit the form.
          event.preventDefault();
          const typed = find.value.trim();
          if (!typed) {
            return;
          }
          // Only the whole band ticks a bird, so 1 doesn't tick 11.
          const bird = birds.find(({ band }) => band === key(typed));
          if (bird) {
            bird.box.checked = true;
          }
          else {
            other.value = other.value.trim() ? `${other.value.trim()}, ${typed}` : typed;
          }
          find.value = '';
          show();
          // The form then updates its draft and its Save button.
          (bird ? bird.box : other).dispatchEvent(new Event('input', { bubbles: true }));
        });
      });
    },
  };

})(Drupal, once);
