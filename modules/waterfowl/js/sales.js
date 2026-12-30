/**
 * @file
 * Buttons that fill in a sale, and that hand over a promise with one tap.
 */
(function (Drupal, drupalSettings, once) {

  'use strict';

  /**
   * Make a button.
   */
  function makeButton(text, onClick) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'button button--small';
    button.textContent = text;
    button.addEventListener('click', onClick);
    return button;
  }

  Drupal.behaviors.farmWaterfowlSales = {
    attach(context) {
      once('sales-amounts', '.sales__amounts', context).forEach((bar) => {
        const form = bar.closest('form');
        const field = (name) => form.elements[`sale[eggs][${name}]`];
        // The sales made most often come first, and then plain dozens.
        const recent = drupalSettings.farmWaterfowl.recent ?? [];
        const dozens = [12, 24, 6].map((number) => ({ kind: '', number: String(number), price: '', flock: '' }));
        [...recent, ...dozens].slice(0, 4).forEach((sale) => {
          const flock = sale.flock ? Array.from(field('flock').options).find((option) => option.value === sale.flock) : null;
          if (sale.flock && !flock) {
            return;
          }
          const parts = [
            sale.kind === 'hatching' ? Drupal.t('@number hatching', { '@number': sale.number }) : Drupal.t('@number eggs', { '@number': sale.number }),
            sale.price ? `$${sale.price}` : '',
            flock ? flock.text.replace(/^– /, '') : '',
          ];
          bar.append(makeButton(parts.filter(Boolean).join(' · '), () => {
            field('number').value = sale.number;
            field('price').value = sale.price;
            field('flock').value = sale.flock;
            Array.from(field('kind')).forEach((radio) => {
              radio.checked = radio.value === sale.kind;
            });
            // The form then updates its draft and its Save button.
            field('number').dispatchEvent(new Event('input', { bubbles: true }));
          }));
        });
      });

      once('sales-promise', '.sales__promise', context).forEach((card) => {
        const form = card.closest('form');
        const done = card.querySelector('input[value=done]');
        const button = makeButton(Drupal.t('Handed over'), () => {
          done.checked = true;
          done.dispatchEvent(new Event('input', { bubbles: true }));
          form.requestSubmit(form.querySelector('.form-actions [type=submit], [type=submit]'));
        });
        button.classList.add('sales__done');
        card.querySelector('.sales__choice').before(button);
      });
    },
  };

})(Drupal, drupalSettings, once);
