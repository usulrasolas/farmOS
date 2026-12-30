/**
 * @file
 * Asks only what matters for the move that is being entered.
 *
 * Without this, every question shows, and the server checks the answers.
 */
(function (Drupal, drupalSettings, once) {

  'use strict';

  function start(form) {
    const { places, inside, apart, young } = drupalSettings.farmWaterfowl.move;
    const field = (name) => form.elements[`move[${name}]`];
    const join = form.querySelector('.move__join');
    const question = join.closest('fieldset') ?? join;
    const legend = question.querySelector('.fieldset__label') ?? question.querySelector('legend');
    const usual = legend.textContent;
    const answers = Array.from(join.querySelectorAll('input[type=radio]'));
    // Whether to offer every flock, and not only the ones at the place.
    let all = false;

    const more = document.createElement('button');
    more.type = 'button';
    more.className = 'button button--small move__all';
    more.textContent = Drupal.t('Change their flock too');
    more.addEventListener('click', () => {
      all = true;
      update(true);
      answers.find((answer) => !answer.closest('.js-form-type-radio').hidden)?.focus();
    });
    question.after(more);

    const show = (selector, shown) => {
      const element = form.querySelector(selector);
      if (element) {
        element.hidden = !shown;
      }
    };

    /**
     * Show the questions for what is filled in.
     *
     * An answer that no longer fits is dropped when the user changed something.
     * When the form was filled in again, its answer is shown instead.
     */
    function update(changed) {
      const banded = (field('bands')?.value ?? '').trim() !== '';
      const who = banded ? '' : field('who').value;
      const isFlock = who.startsWith('flock:');
      const own = inside[who] ?? [];
      const place = places[field('place')?.value];
      // Those that go home are in that flock already.
      const hosts = place && !place.hosts.some((id) => own.includes(id)) ? place.hosts : [];

      show('.move__young', who.startsWith('young:'));
      // Adults without bands have no banding reminder that needs this.
      const stage = form.querySelector('.move__stage');
      if (stage) {
        (stage.closest('fieldset') ?? stage).hidden = !young.includes(who);
      }
      show('.move__home', isFlock);
      show('.move__bring', apart.includes(who));

      const fits = ({ value }) => {
        if (value === 'stay') {
          return hosts.length > 0 || all;
        }
        if (value === 'own') {
          return all && isFlock && own.length > 1;
        }
        const id = value.replace('flock:', '');
        return (all && value !== who) || hosts.includes(id);
      };
      const checked = answers.find((answer) => answer.checked);
      if (checked && !fits(checked)) {
        if (changed) {
          checked.checked = false;
        }
        else {
          all = true;
        }
      }
      answers.forEach((answer) => {
        answer.closest('.js-form-type-radio').hidden = !fits(answer);
      });
      question.hidden = !hosts.length && !all;
      more.hidden = all;
      legend.textContent = hosts.length
        ? Drupal.t('@place belongs to @flocks. Do the birds join that flock?', { '@place': place.name, '@flocks': place.flocks })
        : usual;
    }

    ['input', 'change'].forEach((type) => form.addEventListener(type, () => update(true)));
    // These fill in the form again, or clear it, without an input event.
    form.addEventListener('click', (event) => {
      // The button is gone from the page by now, so look only at itself.
      if (event.target.closest('button') && event.target !== more) {
        setTimeout(() => update(false));
      }
    });
    form.addEventListener('submit', () => setTimeout(() => {
      all = false;
      update(false);
    }));
    update(false);
  }

  Drupal.behaviors.farmWaterfowlMove = {
    attach(context) {
      once('move', 'form.daily-round', context).filter((form) => form.querySelector('.move__join')).forEach(start);
    },
  };

})(Drupal, drupalSettings, once);
