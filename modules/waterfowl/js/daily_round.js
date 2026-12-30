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

  /**
   * Open and show the flock that a code at a pen asks for.
   */
  function showFlock(form) {
    const id = new URLSearchParams(window.location.search).get('flock');
    const box = /^\d+$/.test(id ?? '') && inputOf(form, id);
    const card = box && box.closest('.daily-round__flock');
    if (card) {
      card.classList.add('daily-round__here');
      if (card.tagName === 'DETAILS') {
        card.open = true;
      }
      // Wait until the reminders and the lines of today have their height.
      setTimeout(() => card.scrollIntoView({ block: 'start' }), 100);
    }
  }

  /**
   * Get the first box of a flock.
   */
  function inputOf(form, id) {
    return Array.from(form.elements).find((input) => input.name.startsWith(`flocks[${id}][`));
  }

  function start(form) {
    const settings = drupalSettings.farmWaterfowl;
    const store = `farmWaterfowl.${settings.uid}${settings.store ? `.${settings.store}` : ''}`;
    const queueKey = `${store}.queue`;
    const draftKey = `${store}.draft`;
    const noticeKey = `${store}.notice`;
    const status = form.querySelector('.daily-round__status');
    const button = form.querySelector('[type=submit]');
    const inputs = Array.from(form.elements).filter((input) => /^(day|doses|open|stock|feed|flocks|batches|set|brood|change|fate|young|add|unbanded|checks|give|treated|sale|buyer|hold|promised|bought|trip|move)\[/.test(input.name));

    let sending = false;
    let retryTimer = null;
    // What the status area says besides the rounds that are kept.
    let notice = null;
    // Why the last send didn't get through: offline, login or server.
    let trouble = 'offline';
    // The day of the lines that say what was saved today.
    let shownDay = new Date().toDateString();
    // The box for an earlier day, which only the daily round has.
    const dayBox = inputs.find((input) => input.name === 'day[date]');
    // The day that the lines are about, where a blank is today.
    let linesDay = '';
    // The lines of today, while those of another day are shown.
    let todayNodes = null;

    const queue = () => read(queueKey, []);
    const storeQueue = (items) => localStorage.setItem(queueKey, JSON.stringify(items));

    const isTick = (input) => input.type === 'radio' || input.type === 'checkbox';

    const isFeedPicker = (input) => input.type === 'select-one' && input.name.endsWith('[type]');

    /**
     * Get the box that a tick is about, if that tick is on from the start.
     */
    const hatchedBox = (input) => (/^batches\[\d+\]\[brooder\]$/.test(input.name) ? input.name.replace('[brooder]', '[hatched]') : null);

    /**
     * Whether a feed is picked for an amount that is still blank.
     *
     * The feed used last is already picked, so by itself it isn't an entry. The
     * same goes for a tick that is on from the start.
     */
    function isUnused(input) {
      const hatched = hatchedBox(input);
      if (hatched) {
        return !Number(form.elements[hatched]?.value);
      }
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
          input.checked = (fields[input.name] ?? '') === input.value || (hatchedBox(input) !== null && fields[hatchedBox(input)] === undefined);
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

    /**
     * Whether anything was entered. A day says only when.
     */
    const hasEntry = (fields) => Object.keys(fields).some((name) => !name.startsWith('day['));

    function updateButton() {
      // An amount and its feed are one entry, and so are bands and their color.
      // A medicine, a sale, a purchase or a move is one entry with everything about it.
      const count = new Set(Object.keys(getFields())
        .filter((name) => !/\[(type|color|new_color)\]$|^(buyer|hold|trip|day)\[/.test(name))
        .map((name) => name.match(/^(give|unbanded|move|(treated|sale|promised|bought)\[\w+\])/)?.[0] ?? name)).size;
      button.value = count ? Drupal.formatPlural(count, 'Save 1 entry', 'Save @count entries') : Drupal.t('Save');
      const day = dayBox ? dayBox.value : '';
      if (day) {
        const name = new Date(`${day}T12:00`).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
        button.value = Drupal.t('@save for @day', { '@save': button.value, '@day': name });
      }
      form.classList.toggle('daily-round--earlier', !!day);
    }

    function saveDraft() {
      const fields = getFields();
      try {
        if (hasEntry(fields)) {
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
          if (hasEntry(getFields())) {
            notice = { text: Drupal.t('Save what is in the form first.'), state: 'info' };
          }
          else {
            setFields(item.fields);
            changeDay();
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
      if (!settings.reload || !notice?.logs || queue().length || hasEntry(getFields())) {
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
      // What was answered is done, so it goes away.
      Object.keys(item.fields).filter((name) => /^(doses|open)\[/.test(name)).forEach((name) => {
        const card = form.querySelector('.daily-round__care');
        form.querySelector(`[name="${name}"]`)?.closest('[data-care]')?.remove();
        if (card && !card.querySelector('[data-care]')) {
          card.remove();
        }
      });
      if (linesDay) {
        // Another day was picked in the meantime, so keep these for later.
        todayNodes = null;
        loadDay();
      }
      else {
        showLines(answer.today ?? {});
      }
    }

    const dayLines = () => Array.from(form.querySelectorAll('[data-today]'));

    /**
     * Show what was saved on a day, on each flock and feeding group.
     */
    function showLines(lines) {
      shownDay = new Date().toDateString();
      dayLines().forEach((element) => {
        const key = element.dataset.today;
        const data = lines[key];
        if (!data) {
          // An average isn't of one day, so it stays until there is a new one.
          if (!key.startsWith('count-')) {
            element.replaceChildren();
          }
          return;
        }
        element.replaceChildren(data.title);
        data.entries.forEach((entry, index) => {
          let item = entry.text;
          if (entry.url) {
            item = document.createElement('a');
            item.href = entry.url;
            item.dataset.entry = JSON.stringify(entry);
            item.textContent = entry.text;
          }
          element.append(index ? ' · ' : ' ', item);
        });
      });
    }

    /**
     * Get the lines of the day in the box.
     */
    async function loadDay() {
      const day = linesDay;
      try {
        const response = await fetchWithTimeout(`${settings.dayUrl}?date=${encodeURIComponent(day)}`, {});
        const answer = await response.json();
        if (response.ok && linesDay === day) {
          showLines(answer.lines);
        }
      }
      catch (e) {
        // Without a connection the form just can't say what is in already.
      }
    }

    /**
     * Show the lines that go with the day in the box.
     */
    function changeDay() {
      const day = dayBox ? dayBox.value : '';
      updateButton();
      if (day === linesDay) {
        return;
      }
      if (!linesDay) {
        todayNodes = new Map(dayLines().map((element) => [element, Array.from(element.childNodes)]));
      }
      linesDay = day;
      if (!day && todayNodes) {
        todayNodes.forEach((nodes, element) => element.replaceChildren(...nodes));
        todayNodes = null;
        return;
      }
      showLines({});
      loadDay();
    }

    /**
     * Add the button that picks yesterday with one tap.
     */
    function addYesterday() {
      const yesterday = document.createElement('button');
      yesterday.type = 'button';
      yesterday.className = 'button button--small daily-round__yesterday';
      yesterday.textContent = Drupal.t('Yesterday');
      yesterday.addEventListener('click', () => {
        const date = new Date();
        date.setDate(date.getDate() - 1);
        const two = (number) => String(number).padStart(2, '0');
        const day = `${date.getFullYear()}-${two(date.getMonth() + 1)}-${two(date.getDate())}`;
        // A second tap goes back to today.
        dayBox.value = dayBox.value === day ? '' : day;
        dayBox.dispatchEvent(new Event('input', { bubbles: true }));
      });
      dayBox.closest('.daily-round__day').append(yesterday);
    }

    /**
     * Change or remove one entry, and then show the lines again.
     */
    async function sendChange(body) {
      const tokenResponse = await fetchWithTimeout(settings.tokenUrl, {});
      const response = await fetchWithTimeout(settings.changeUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': await tokenResponse.text() },
        body: JSON.stringify({ uid: settings.uid, day: linesDay, ...body }),
      });
      if (response.status === 422) {
        return (await response.json()).message;
      }
      if (!response.ok) {
        throw new Error('Not changed');
      }
      showLines((await response.json()).lines);
      return null;
    }

    /**
     * Open the boxes to change an entry, below the line that it is in.
     */
    function openEntry(link) {
      const entry = JSON.parse(link.dataset.entry);
      const open = form.querySelector('.daily-round__change');
      const same = open && open.dataset.log === String(entry.id);
      open?.remove();
      if (same) {
        return;
      }
      const panel = document.createElement('div');
      panel.className = 'daily-round__change';
      panel.dataset.log = entry.id;
      const boxes = entry.fields.map((field) => {
        const label = document.createElement('label');
        const box = document.createElement('input');
        box.type = 'text';
        box.inputMode = 'decimal';
        box.autocomplete = 'off';
        box.className = 'form-element form-text';
        box.value = field.value;
        label.append(field.label, box);
        panel.append(label);
        return box;
      });
      const message = document.createElement('div');
      message.setAttribute('role', 'status');
      const run = async (body) => {
        message.textContent = Drupal.t('Saving…');
        try {
          const error = await sendChange({ log: entry.id, ...body });
          if (error === null) {
            panel.remove();
            return;
          }
          message.textContent = error;
        }
        catch (e) {
          message.textContent = Drupal.t('Not changed, because there is no connection or you are logged out. Try again later.');
        }
      };
      const add = (text, primary, action) => {
        const element = document.createElement('button');
        element.type = 'button';
        element.className = `button${primary ? ' button--primary' : ''}`;
        element.textContent = text;
        element.addEventListener('click', () => action(element));
        panel.append(element);
      };
      const save = () => run({ amounts: boxes.map((box) => box.value) });
      if (boxes.length) {
        add(Drupal.t('Save change'), true, save);
      }
      let sure = false;
      add(Drupal.t('Remove'), false, (element) => {
        if (sure) {
          run({ remove: true });
        }
        sure = true;
        element.textContent = Drupal.t('Tap again to remove');
      });
      add(Drupal.t('Close'), false, () => panel.remove());
      panel.append(message);
      // These boxes aren't part of the round.
      panel.addEventListener('input', (event) => event.stopPropagation());
      panel.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && event.target.matches('input')) {
          event.preventDefault();
          save();
        }
      });
      link.closest('[data-today]').after(panel);
      boxes[0]?.focus();
      boxes[0]?.select();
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
      if (!hasEntry(fields)) {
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
      changeDay();
      saveDraft();
      flush();
    });

    form.addEventListener('input', () => {
      if (notice) {
        notice = null;
        render();
      }
      changeDay();
      saveDraft();
    });
    form.addEventListener('click', (event) => {
      const link = event.target.closest('[data-entry]');
      if (link && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
        event.preventDefault();
        openEntry(link);
      }
    });
    window.addEventListener('online', flush);
    document.addEventListener('visibilitychange', () => {
      // A page that stayed open overnight has the lines of the day before.
      if (!document.hidden && shownDay !== new Date().toDateString()) {
        todayNodes = null;
        if (!linesDay) {
          showLines({});
        }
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
    if (dayBox) {
      addYesterday();
    }
    const reloaded = notice !== null;
    const draft = read(draftKey, null);
    if (draft) {
      setFields(draft);
      changeDay();
      notice = { text: Drupal.t('What you typed earlier is still here. It is not saved yet.'), state: 'info' };
    }
    showFlock(form);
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
