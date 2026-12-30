/**
 * @file
 * Sends a form in the background and keeps it until it is saved.
 *
 * All the forms of this module use this. Each has its own storage.
 *
 * Pressing Save first writes the round to this phone's storage, and only then
 * sends it. The round is deleted from the phone only when the server answers
 * with the round's own ID. Until then it is sent again and again, which is safe
 * because the server saves each ID at most once.
 */
(function (Drupal, drupalSettings, once) {

  'use strict';

  const RETRY_MS = 30000;
  const TIMEOUT_MS = 20000;

  /**
   * Make a random UUID. crypto.randomUUID() is missing on plain HTTP sites.
   */
  function uuid() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return hex.replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5');
  }

  /**
   * Read a value from this phone's storage.
   */
  function read(key, fallback) {
    try {
      return JSON.parse(localStorage.getItem(key)) ?? fallback;
    }
    catch (e) {
      return fallback;
    }
  }

  /**
   * Fetch, but give up when the server takes too long.
   */
  function fetchWithTimeout(url, options) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), TIMEOUT_MS);
    return fetch(url, { cache: 'no-store', credentials: 'same-origin', signal: controller.signal, ...options })
      .finally(() => clearTimeout(timer));
  }

  function start(form) {
    const settings = drupalSettings.farmWaterfowl;
    const store = `farmWaterfowl.${settings.uid}${settings.store ? `.${settings.store}` : ''}`;
    const queueKey = `${store}.queue`;
    const draftKey = `${store}.draft`;
    const noticeKey = `${store}.notice`;
    const status = form.querySelector('.daily-round__status');
    const button = form.querySelector('[type=submit]');
    const inputs = Array.from(form.elements).filter((input) => /^(feed|flocks|batches|set|brood|change|fate|young|add|unbanded|checks|give|treated|sale|buyer|hold|promised|bought|trip|move)\[/.test(input.name));

    let sending = false;
    let retryTimer = null;
    // What the status area says besides the rounds that are kept.
    let notice = null;
    // Why the last send didn't get through: offline, login or server.
    let trouble = 'offline';
    // The day of the lines that say what was saved today.
    let shownDay = new Date().toDateString();

    const queue = () => read(queueKey, []);
    const storeQueue = (items) => localStorage.setItem(queueKey, JSON.stringify(items));

    const isTick = (input) => input.type === 'radio' || input.type === 'checkbox';

    const isFeedPicker = (input) => input.type === 'select-one' && input.name.endsWith('[type]');

    /**
     * Whether a feed is picked for an amount that is still blank.
     *
     * The feed used last is already picked, so by itself it isn't an entry.
     */
    function isUnused(input) {
      return isFeedPicker(input) && form.elements[input.name.replace('[type]', '[amount]')].value.trim() === '';
    }

    /**
     * Get everything filled in, as a map of input name to value.
     */
    function getFields() {
      const fields = {};
      inputs.forEach((input) => {
        if ((!isTick(input) || input.checked) && input.value.trim() !== '' && !isUnused(input)) {
          fields[input.name] = input.value;
        }
      });
      return fields;
    }

    /**
     * Fill in the form from a map, and clear everything that isn't in it.
     *
     * Only a picked feed stays as it is, ready for the next round.
     */
    function setFields(fields) {
      inputs.forEach((input) => {
        if (isTick(input)) {
          // A blank choice, such as no color, is picked when there is no other.
          input.checked = (fields[input.name] ?? '') === input.value;
        }
        else if (!isFeedPicker(input)) {
          input.value = fields[input.name] ?? '';
        }
        else if (fields[input.name] !== undefined) {
          input.value = fields[input.name];
          // A feed that was taken off the list has to be picked again.
          input.selectedIndex = Math.max(input.selectedIndex, 0);
        }
      });
      form.querySelectorAll('details').forEach((details) => {
        details.open = inputs.some((input) => details.contains(input) && (fields[input.name] !== undefined || (isFeedPicker(input) && input.value !== '')));
      });
      updateButton();
    }

    /**
     * Turn names such as flocks[5][problem][kind] into nested objects.
     */
    function nest(fields) {
      const root = {};
      Object.entries(fields).forEach(([name, value]) => {
        const path = name.replaceAll(']', '').split('[');
        const last = path.pop();
        path.reduce((object, key) => (object[key] ??= {}), root)[last] = value;
      });
      return root;
    }

    function updateButton() {
      // An amount and its feed are one entry, and so are bands and their color.
      // A medicine, a sale, a purchase or a move is one entry with everything about it.
      const count = new Set(Object.keys(getFields())
        .filter((name) => !/\[(type|color|new_color)\]$|^(buyer|hold|trip)\[/.test(name))
        .map((name) => name.match(/^(give|unbanded|move|(treated|sale|promised|bought)\[\w+\])/)?.[0] ?? name)).size;
      button.value = count ? Drupal.formatPlural(count, 'Save 1 entry', 'Save @count entries') : Drupal.t('Save');
    }

    function saveDraft() {
      const fields = getFields();
      try {
        if (Object.keys(fields).length) {
          localStorage.setItem(draftKey, JSON.stringify(fields));
        }
        else {
          localStorage.removeItem(draftKey);
        }
      }
      catch (e) {
        // Without storage there is no draft, and the form still works.
      }
    }

    /**
     * Add a message. Its state is saved, error, sending, waiting or info.
     */
    function line(text, state) {
      const element = document.createElement('div');
      element.className = `daily-round__line--${state}`;
      element.textContent = text;
      status.append(element);
      return element;
    }

    /**
     * Show the state of every round that isn't done yet, and the last notice.
     */
    function render() {
      status.replaceChildren();
      const items = queue();
      const waiting = items.filter((item) => !item.error).length;
      if (notice) {
        const element = line(notice.text, notice.state);
        (notice.logs ?? []).forEach((log) => {
          const link = document.createElement('a');
          link.href = log.url;
          link.textContent = log.name;
          element.append(document.createElement('br'), link);
        });
      }
      if (waiting && sending) {
        line(Drupal.t('Saving…'), 'sending');
      }
      else if (waiting) {
        const element = line(Drupal.formatPlural(waiting, 'What you saved is kept on this phone.', '@count saves are kept on this phone.') + ' ', 'waiting');
        if (trouble === 'login') {
          const link = document.createElement('a');
          link.href = settings.loginUrl;
          link.textContent = Drupal.t('Log in to send it');
          element.append(link);
        }
        else if (trouble === 'server') {
          element.append(Drupal.t('The server had a problem. It will try again shortly.'));
        }
        else {
          element.append(Drupal.t('It will send when the connection is back. Leave this page open, or open it again later.'));
        }
      }
      items.filter((item) => item.error).forEach((item) => {
        const element = line(`${Drupal.t('Not saved.')} ${item.error} `, 'error');
        const change = document.createElement('button');
        change.type = 'button';
        change.className = 'button button--small';
        change.textContent = Drupal.t('Change it');
        change.addEventListener('click', () => {
          if (Object.keys(getFields()).length) {
            notice = { text: Drupal.t('Save what is in the form first.'), state: 'info' };
          }
          else {
            setFields(item.fields);
            saveDraft();
            storeQueue(queue().filter((other) => other.round.id !== item.round.id));
            // A box or a feed that is gone can't be filled in, so go on saying why.
            const gone = Object.entries(item.fields).some(([name, value]) => !inputs.some((input) => input.name === name && input.value === value));
            notice = gone ? { text: item.error, state: 'error' } : null;
          }
          render();
        });
        element.append(change);
      });
    }

    /**
     * Load the page again, because what was saved changes what is on it.
     *
     * This waits while there is something in the form.
     */
    function reload() {
      if (!settings.reload || !notice?.logs || queue().length || Object.keys(getFields()).length) {
        return;
      }
      try {
        sessionStorage.setItem(noticeKey, JSON.stringify(notice));
      }
      catch (e) {
        // The page then loads without saying what was saved.
      }
      window.location.reload();
    }

    /**
     * Send one round. Throws if it isn't known whether the server saved it.
     */
    async function send(item) {
      const tokenResponse = await fetchWithTimeout(settings.tokenUrl, {});
      if (!tokenResponse.ok) {
        throw new Error('No token');
      }
      const response = await fetchWithTimeout(settings.saveUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': await tokenResponse.text() },
        body: JSON.stringify(item.round),
      });
      if (response.status === 401 || response.status === 403) {
        trouble = 'login';
        throw new Error('Logged out');
      }
      if (response.status >= 500) {
        trouble = 'server';
        throw new Error('Server error');
      }
      const answer = await response.json();
      if (response.status === 400 || response.status === 422) {
        storeQueue(queue().map((other) => (other.round.id === item.round.id ? { ...other, error: answer.message } : other)));
        return;
      }
      if (!response.ok || answer.saved !== item.round.id) {
        throw new Error('Not confirmed');
      }
      storeQueue(queue().filter((other) => other.round.id !== item.round.id));
      notice = {
        text: answer.logs.length ? Drupal.formatPlural(answer.logs.length, 'Saved 1 record:', 'Saved @count records:') : Drupal.t('Saved.'),
        logs: answer.logs,
        state: 'saved',
      };
      showToday(answer.today ?? {});
    }

    /**
     * Show what was saved today, on each flock and feeding group.
     */
    function showToday(today) {
      shownDay = new Date().toDateString();
      form.querySelectorAll('[data-today]').forEach((element) => {
        const key = element.dataset.today;
        // An average isn't of one day, so it stays until there is a new one.
        element.textContent = today[key] ?? (key.startsWith('count-') ? element.textContent : '');
      });
    }

    /**
     * Send the rounds one at a time, oldest first, until one doesn't get through.
     */
    async function flush() {
      if (sending) {
        return;
      }
      clearTimeout(retryTimer);
      sending = true;
      trouble = 'offline';
      render();
      try {
        let item;
        while ((item = queue().find((other) => !other.error))) {
          await send(item);
          render();
        }
      }
      catch (e) {
        retryTimer = setTimeout(flush, RETRY_MS);
      }
      sending = false;
      render();
      reload();
    }

    form.addEventListener('submit', (event) => {
      const fields = getFields();
      if (!Object.keys(fields).length) {
        event.preventDefault();
        // After a double tap, go on showing what the first one did.
        if (!queue().length && !notice?.logs) {
          notice = { text: Drupal.t('Nothing to save yet.'), state: 'info' };
          render();
        }
        return;
      }
      const item = {
        fields,
        round: {
          uid: settings.uid,
          id: uuid(),
          timestamp: Math.floor(Date.now() / 1000),
          ...nest(fields),
        },
      };
      try {
        storeQueue([...queue(), item]);
      }
      catch (e) {
        // This phone can't store it, so let the browser submit the form.
        return;
      }
      event.preventDefault();
      notice = null;
      setFields({});
      saveDraft();
      flush();
    });

    form.addEventListener('input', () => {
      if (notice) {
        notice = null;
        render();
      }
      updateButton();
      saveDraft();
    });
    window.addEventListener('online', flush);
    document.addEventListener('visibilitychange', () => {
      // A page that stayed open overnight has the lines of the day before.
      if (!document.hidden && shownDay !== new Date().toDateString()) {
        showToday({});
      }
      if (!document.hidden && queue().length) {
        flush();
      }
    });

    try {
      notice = JSON.parse(sessionStorage.getItem(noticeKey));
      sessionStorage.removeItem(noticeKey);
    }
    catch (e) {
      // There is nothing to show.
    }
    const reloaded = notice !== null;
    const draft = read(draftKey, null);
    if (draft) {
      setFields(draft);
      notice = { text: Drupal.t('What you typed earlier is still here. It is not saved yet.'), state: 'info' };
    }
    if (reloaded && !queue().length) {
      render();
    }
    else {
      flush();
    }
  }

  Drupal.behaviors.farmWaterfowlDailyRound = {
    attach(context) {
      once('daily-round', 'form.daily-round', context).filter((form) => form.querySelector('.daily-round__status')).forEach(start);
    },
  };

})(Drupal, drupalSettings, once);
