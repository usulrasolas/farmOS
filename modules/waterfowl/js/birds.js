/**
 * @file
 * Shows band colors, and finds and ticks bands on the band check.
 */
(function (Drupal, drupalSettings, once) {

  'use strict';

  // How many colors to show at first.
  const SHOWN = 6;

  /**
   * Make a dot in a band's color. A name that CSS doesn't know has no dot.
   */
  function dot(color) {
    const element = document.createElement('span');
    element.className = 'band-dot';
    const name = color.toLowerCase().replaceAll(' ', '');
    // CSS has silver and gold, but not copper.
    element.style.backgroundColor = name === 'copper' ? '#b87333' : name;
    element.hidden = !element.style.backgroundColor;
    return element;
  }

  /**
   * Split a band into color and number, like BandList::split() on the server.
   */
  function split(band) {
    const colors = [...(drupalSettings.farmWaterfowl.colors ?? [])].sort((a, b) => b.length - a.length);
    const found = [];
    let number = band;
    colors.forEach((color) => {
      const rest = number.replace(new RegExp(`(?<!\\p{L})${color.replaceAll(' ', ' ?')}(?!\\p{L})`, 'giu'), ' ');
      if (rest !== number) {
        found.push(color);
        number = rest;
      }
    });
    const key = (text) => text.toLowerCase().replace(/\s+/g, '');
    return found.length === 1 ? { color: found[0], number: key(number).replace(/^-+|-+$/g, '') } : { color: '', number: key(band) };
  }

  Drupal.behaviors.farmWaterfowlBandColors = {
    attach(context) {
      once('band-colors', '.birds__colors', context).forEach((picker) => {
        const inputs = Array.from(picker.querySelectorAll('input[type=radio]'));
        inputs.filter((input) => input.value).forEach((input) => input.labels[0].prepend(dot(input.value)));
        // The colors used last come first. The rest are behind a button.
        const more = inputs.slice(1 + SHOWN).map((input) => input.closest('.js-form-type-radio'));
        if (more.length > 1) {
          more.forEach((item) => item.classList.add('birds__more'));
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'button button--small birds__more-button';
          button.textContent = Drupal.t('More colors');
          button.addEventListener('click', () => {
            picker.classList.add('is-open');
            button.remove();
            more[0].querySelector('input').focus();
          });
          more.at(-1).after(button);
        }
        // Typing a new color is only needed when it isn't in the whole list.
        const added = picker.parentElement.querySelector('.birds__new-color');
        added?.classList.toggle('birds__more-field', more.length > 1);
      });
    },
  };

  Drupal.behaviors.farmWaterfowlBandCheck = {
    attach(context) {
      once('band-check', '.band-check', context).forEach((card) => {
        const find = card.querySelector('.band-check__find');
        const other = card.querySelector('textarea[name$="[other]"]');
        const birds = Array.from(card.querySelectorAll('.band-check__birds .js-form-type-checkbox')).map((item) => ({
          item,
          box: item.querySelector('input'),
          ...split(item.querySelector('label').textContent.trim()),
        }));
        // The color that is picked to show only those bands.
        let shown = '';

        // What is typed, with the picked color if it names none.
        const typed = () => {
          const band = split(find.value.trim());
          return { color: band.color || shown, number: band.number };
        };
        const show = () => {
          const { color, number } = typed();
          birds.forEach((bird) => {
            bird.item.hidden = (color && bird.color !== color) || !bird.number.includes(number);
          });
        };

        const colors = [...new Set(birds.map(({ color }) => color))].filter(Boolean);
        if (colors.length > 1) {
          const bar = document.createElement('div');
          bar.className = 'band-check__colors';
          const buttons = ['', ...colors].map((color) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'button button--small';
            button.textContent = color || Drupal.t('All');
            button.setAttribute('aria-pressed', String(color === shown));
            if (color) {
              button.prepend(dot(color));
            }
            button.addEventListener('click', () => {
              shown = color;
              buttons.forEach((each) => each.setAttribute('aria-pressed', String(each === button)));
              show();
            });
            return button;
          });
          bar.append(...buttons);
          find.closest('.form-item').before(bar);
        }

        find.addEventListener('input', show);
        find.addEventListener('keydown', (event) => {
          if (event.key !== 'Enter') {
            return;
          }
          // Enter would submit the form.
          event.preventDefault();
          const text = find.value.trim();
          if (!text) {
            return;
          }
          // Only the whole number ticks a bird, so 1 doesn't tick 11. A bird
          // without a color comes first when no color was given.
          const { color, number } = typed();
          const same = birds.filter((bird) => bird.number === number);
          const exact = same.filter((bird) => bird.color === color);
          const matches = exact.length || color ? exact : same;
          if (matches.length > 1) {
            // Leave the birds with this number on the screen to tap one.
            return;
          }
          const [bird] = matches;
          if (bird) {
            bird.box.checked = true;
          }
          else {
            const band = shown && !split(text).color ? `${shown} ${text}` : text;
            other.value = other.value.trim() ? `${other.value.trim()}, ${band}` : band;
          }
          find.value = '';
          show();
          // The form then updates its draft and its Save button.
          (bird ? bird.box : other).dispatchEvent(new Event('input', { bubbles: true }));
        });
      });
    },
  };

})(Drupal, drupalSettings, once);
