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
            sale.price ? `${drupalSettings.farmWaterfowl.symbol}${sale.price}` : '',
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

      // The price list fills in the total, until somebody types another one.
      once('sales-prices', 'form.daily-round', context).forEach((form) => {
        const prices = drupalSettings.farmWaterfowl.prices ?? {};
        Object.entries({ eggs: 'kind', young: 'who', birds: '' }).forEach(([part, choice]) => {
          const number = form.elements[`sale[${part}][number]`];
          const price = form.elements[`sale[${part}][price]`];
          const pick = choice ? form.elements[`sale[${part}][${choice}]`] : null;
          const list = prices[part] ?? {};
          if (!number || !price || !Object.keys(list).length) {
            return;
          }
          let filled = null;
          const bands = part === 'birds' ? form.elements['sale[birds][bands]'] : null;
          const fill = () => {
            if (price.value !== '' && price.value !== filled) {
              return;
            }
            const found = list[pick?.value ?? ''] ?? list[''];
            // Single bands only, as a run such as 1 to 5 is counted on saving.
            const banded = bands && /^[^,\n]*\d[^,\n]*([,\n][^,\n]*\d[^,\n]*)*$/.test(bands.value.trim()) && !/\bto\b/i.test(bands.value) ? bands.value.trim().split(/[,\n]/).length : 0;
            const count = Number(number.value) || banded;
            const before = price.value;
            price.value = found && count > 0 ? ((Math.round((100 * found[0] * count) / found[1])) / 100).toFixed(2) : '';
            filled = price.value;
            if (price.value !== before) {
              price.dispatchEvent(new Event('input', { bubbles: true }));
            }
          };
          form.addEventListener('input', ({ target }) => {
            if (target !== price && target.name?.startsWith(`sale[${part}]`)) {
              fill();
            }
          });
          form.addEventListener('change', ({ target }) => {
            if (target !== price && target.name?.startsWith(`sale[${part}]`)) {
              fill();
            }
          });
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
