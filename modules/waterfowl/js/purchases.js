/**
 * @file
 * Buttons that fill in something that was bought before.
 */
(function (Drupal, drupalSettings, once) {

  'use strict';

  /**
   * Write what a button fills in.
   */
  function describe(part, values) {
    const { symbol, weight } = drupalSettings.farmWaterfowl;
    const amount = part === 'feed'
      ? [values.feed, `${values.bags ? `${values.bags} × ` : ''}${values.size} ${weight}`]
      : [`${values.number ? `${values.number} × ` : ''}${values.name}`];
    return [...amount, values.cost ? `${symbol}${values.cost}` : ''].filter(Boolean).join(' · ');
  }

  Drupal.behaviors.farmWaterfowlPurchases = {
    attach(context) {
      once('purchases-repeat', '.purchases__repeat', context).forEach((bar) => {
        const { part } = bar.dataset;
        const form = bar.closest('form');
        const rows = Array.from(bar.closest('fieldset').querySelectorAll('.purchases__row')).map((row, index) => ({
          row,
          field: (name) => form.elements[`bought[${part}${index + 1}][${name}]`],
        }));
        (drupalSettings.farmWaterfowl.recent?.[part] ?? []).forEach((values) => {
          // Skip a feed that was taken off the list.
          if (!rows.length || (part === 'feed' && !Array.from(rows[0].field('feed').options).some((option) => option.value === values.feed))) {
            return;
          }
          const same = Object.keys(values).filter((name) => name !== 'cost');
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'button button--small';
          button.textContent = describe(part, values);
          button.addEventListener('click', () => {
            // A second tap must not enter it twice, so it goes to the cost.
            const filled = rows.find(({ field }) => same.every((name) => field(name).value === values[name]));
            const free = rows.find(({ field }) => Object.keys(values).every((name) => field(name).value.trim() === ''));
            const target = filled ?? free ?? rows.at(-1);
            const details = target.row.closest('details');
            if (details) {
              details.open = true;
            }
            if (target !== free) {
              target.field('cost').focus();
              return;
            }
            Object.entries(values).forEach(([name, value]) => {
              target.field(name).value = value;
            });
            // The form then updates its draft and its Save button.
            target.field('cost').dispatchEvent(new Event('input', { bubbles: true }));
          });
          bar.append(button);
        });
        // Without buttons the bar would only be a gap.
        bar.hidden = !bar.childElementCount;
      });
    },
  };

})(Drupal, drupalSettings, once);
