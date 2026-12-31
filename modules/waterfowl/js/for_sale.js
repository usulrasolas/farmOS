/**
 * @file
 * Copies or shares the list for buyers.
 */

((Drupal, once) => {
  Drupal.behaviors.waterfowlForSale = {
    attach(context) {
      once('for-sale', '#waterfowl-for-sale', context).forEach((box) => {
        const buttons = box.parentElement.querySelector('.for-sale__buttons');
        const status = buttons.querySelector('[role="status"]');
        const copy = buttons.querySelector('[data-for-sale="copy"]');
        const share = buttons.querySelector('[data-for-sale="share"]');

        copy.hidden = false;
        copy.addEventListener('click', async () => {
          let copied = false;
          try {
            await navigator.clipboard.writeText(box.value);
            copied = true;
          } catch {
            // Browsers have no clipboard for pages without HTTPS. This older
            // way copies what is selected.
            box.select();
            copied = document.execCommand('copy');
          }
          status.textContent = copied
            ? Drupal.t('Copied.')
            : Drupal.t('Your browser didn’t copy it. It is selected, so copy it yourself.');
        });

        // Only phones have it, and only on pages with HTTPS.
        if (navigator.share) {
          share.hidden = false;
          share.addEventListener('click', () => {
            // Closing the list of apps without a choice isn't an error.
            navigator.share({ text: box.value }).catch(() => {});
          });
        }
      });
    },
  };
})(Drupal, once);
