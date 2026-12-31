/**
 * @file
 * Adds a button to take or pick a photo, and makes the photo small.
 *
 * The photo goes as text into the hidden box of the form, so it is kept and sent
 * together with everything else in it.
 */
(function (Drupal, once) {

  'use strict';

  const MAX_SIDE = 1280;
  const MAX_BYTES = 200000;

  /**
   * Load a picture, turned the way it was taken.
   */
  function load(file) {
    return new Promise((resolve, reject) => {
      const image = new Image();
      const url = URL.createObjectURL(file);
      image.onload = () => {
        URL.revokeObjectURL(url);
        resolve(image);
      };
      image.onerror = () => {
        URL.revokeObjectURL(url);
        reject(new Error('Not a picture'));
      };
      image.src = url;
    });
  }

  /**
   * Draw a picture small enough, as text.
   *
   * Only the pixels are drawn, so where it was taken isn't in it. The quality
   * goes down first, and then the size.
   */
  function shrink(image) {
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d');
    const longest = Math.max(image.naturalWidth, image.naturalHeight);
    for (let side = Math.min(MAX_SIDE, longest); ; side = Math.floor(side * 0.75)) {
      canvas.width = Math.max(1, Math.round(image.naturalWidth * side / longest));
      canvas.height = Math.max(1, Math.round(image.naturalHeight * side / longest));
      // A picture that is clear in places would be black there.
      context.fillStyle = '#fff';
      context.fillRect(0, 0, canvas.width, canvas.height);
      context.drawImage(image, 0, 0, canvas.width, canvas.height);
      for (const quality of [0.8, 0.6, 0.4, 0.25]) {
        const text = canvas.toDataURL('image/jpeg', quality);
        // Four characters of the text are three bytes.
        if (text.length * 0.75 <= MAX_BYTES || side < 100) {
          return text;
        }
      }
    }
  }

  function start(box) {
    const form = box.form;
    const submit = form.querySelector('[type=submit]');
    const area = document.createElement('div');
    area.className = 'waterfowl-photo';
    const label = document.createElement('label');
    label.className = 'button';
    const name = document.createElement('span');
    const input = document.createElement('input');
    input.type = 'file';
    input.accept = 'image/*';
    input.className = 'visually-hidden';
    label.append(name, input);
    const image = document.createElement('img');
    image.alt = Drupal.t('The photo that will be saved');
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'button';
    remove.textContent = Drupal.t('Remove photo');
    const message = document.createElement('div');
    message.setAttribute('role', 'status');
    area.append(label, remove, image, message);
    box.after(area);

    /**
     * Show the photo that is in the box.
     */
    function show() {
      const has = box.value !== '';
      name.textContent = has ? Drupal.t('Another photo') : Drupal.t('Add a photo');
      image.hidden = !has;
      remove.hidden = !has;
      if (has) {
        image.src = box.value;
      }
      else {
        image.removeAttribute('src');
      }
      if (box.dataset.photo === 'only') {
        submit.hidden = !has;
      }
    }

    function set(value) {
      box.value = value;
      show();
      box.dispatchEvent(new Event('input', { bubbles: true }));
    }

    input.addEventListener('change', async () => {
      const file = input.files[0];
      if (!file) {
        return;
      }
      message.textContent = Drupal.t('Getting the photo ready…');
      // Saving now would leave it for the next entry.
      submit.disabled = true;
      try {
        set(shrink(await load(file)));
        message.textContent = '';
      }
      catch (e) {
        message.textContent = Drupal.t('This file can’t be read as a photo. Try another one.');
      }
      submit.disabled = false;
      // The same file can then be picked again.
      input.value = '';
    });
    remove.addEventListener('click', () => {
      message.textContent = '';
      set('');
    });
    form.addEventListener('waterfowl:filled', show);
    show();
  }

  Drupal.behaviors.farmWaterfowlPhoto = {
    attach(context) {
      once('waterfowl-photo', 'input[data-photo]', context).forEach(start);
    },
  };

})(Drupal, once);
