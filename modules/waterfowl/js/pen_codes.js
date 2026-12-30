/**
 * @file
 * Draws a code for each pen, for the address that is filled in.
 */
(function (Drupal, once, qrcode) {

  'use strict';

  // Scanners need a white edge of 4 modules around the code.
  const EDGE = 4;

  /**
   * Draw a text as a code, as black squares in one path.
   */
  function draw(svg, text) {
    // M still reads with about 15% of the code dirty or torn.
    const code = qrcode(0, 'M');
    code.addData(text);
    code.make();
    const count = code.getModuleCount();
    let squares = '';
    for (let row = 0; row < count; row++) {
      for (let column = 0; column < count; column++) {
        if (code.isDark(row, column)) {
          squares += `M${column + EDGE} ${row + EDGE}h1v1h-1z`;
        }
      }
    }
    const size = count + 2 * EDGE;
    svg.setAttribute('viewBox', `0 0 ${size} ${size}`);
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    path.setAttribute('d', squares);
    svg.replaceChildren(path);
  }

  /**
   * Get the start of the address, or null if it isn't one.
   */
  function origin(text) {
    try {
      const url = new URL(text.trim());
      return /^https?:$/.test(url.protocol) ? url.origin : null;
    }
    catch (e) {
      return null;
    }
  }

  function start(page) {
    const input = page.querySelector('input');
    const warning = page.querySelector('.pen-codes__warning');
    const button = page.querySelector('button');
    if (!input) {
      return;
    }

    function update() {
      const address = origin(input.value);
      let text = '';
      if (!address) {
        text = Drupal.t('Enter the whole address, such as https://farm.example.com.');
      }
      else if (/^(localhost|127\..*|\[::1\])$/.test(new URL(address).hostname)) {
        text = Drupal.t('This address works only on this computer. Wait with printing until phones can reach the site, and enter that address here.');
      }
      warning.textContent = text;
      warning.hidden = text === '';
      button.disabled = !address;
      page.querySelectorAll('[data-flock]').forEach((card) => {
        const svg = card.querySelector('svg');
        const link = card.querySelector('.pen-codes__link');
        link.textContent = address ? address + card.dataset.path : '';
        if (address) {
          draw(svg, link.textContent);
        }
        else {
          svg.replaceChildren();
        }
      });
    }

    input.value = window.location.origin;
    input.addEventListener('input', update);
    input.addEventListener('change', update);
    button.addEventListener('click', () => window.print());
    update();
  }

  Drupal.behaviors.farmWaterfowlPenCodes = {
    attach(context) {
      once('pen-codes', '.pen-codes', context).forEach(start);
    },
  };

})(Drupal, once, qrcode);
