'use strict';

(() => {
  const csrf = document.querySelector('meta[name="sso-csrf"]').content;

  async function request(url, options = {}) {
    const response = await fetch(url, {
      ...options,
      credentials: 'same-origin',
      cache: 'no-store',
      redirect: 'error',
      headers: {'X-SSO-CSRF': csrf},
    });
    if (response.ok) return response;
    const data = await response.json().catch(() => ({}));
    const messages = {
      print_job_changed: 'Die Warteliste wurde inzwischen geändert. Bitte die Seite neu laden.',
      print_file_changed: 'Die Datei wurde inzwischen geändert. Bitte die Seite neu laden und die Datei noch einmal ansehen.',
      print_job_not_found: 'Diese Einreichung ist nicht mehr verfügbar. Bitte die Seite neu laden.',
      print_file_not_found: 'Diese Datei wurde nicht gefunden. Bitte die Seite neu laden.',
      print_already_queued: 'Diese Datei steht bereits in der Warteliste.',
      print_account_limit: 'Für dieses Konto stehen bereits 10 Dateien in der Warteliste.',
      print_queue_full: 'Die Warteliste ist voll.',
      invalid_printer: 'Bitte einen Drucker aus der Liste wählen.',
      invalid_print_file: 'Bitte eine gespeicherte Datei auswählen.',
      invalid_print_text: 'Bitte den Kommentar prüfen. Er darf höchstens 1.000 Zeichen haben.',
      401: 'Die Sitzung ist abgelaufen. Bitte erneut anmelden.',
      403: 'Die Anmeldung oder Berechtigung hat sich geändert. Bitte die Seite neu laden.',
    };
    throw new Error(messages[data.error] || messages[response.status] || 'Der Server konnte die Aktion nicht abschließen.');
  }

  function report(status, text, state) {
    status.textContent = text;
    if (state) status.dataset.state = state;
    else delete status.dataset.state;
    if (state === 'error') status.scrollIntoView({block: 'nearest'});
  }

  const describe = error => error instanceof TypeError
    ? 'Die Verbindung ist unterbrochen. Bitte den Stand prüfen, bevor du es erneut versuchst.' : error.message;

  const formatter = new Intl.DateTimeFormat('de-DE', {dateStyle: 'short', timeStyle: 'short'});
  for (const element of document.querySelectorAll('time')) {
    element.textContent = formatter.format(new Date(element.dateTime));
  }

  function watchImage(image) {
    const missing = () => image.replaceWith('Keine Vorschau');
    if (image.src && image.complete && image.naturalWidth === 0) missing();
    else image.addEventListener('error', missing);
  }
  document.querySelectorAll('.sso-print-thumb img').forEach(watchImage);

  function element(tag, className, ...content) {
    const node = document.createElement(tag);
    node.className = className;
    node.append(...content);
    return node;
  }
  function radio(name, value) {
    const input = document.createElement('input');
    input.type = 'radio';
    input.name = name;
    input.value = value;
    input.required = true;
    return input;
  }

  // Submission
  const submit = document.getElementById('submit-print');
  const container = submit.closest('details');

  // Accounts, offered as in the account menu of the editor.
  const accounts = submit.querySelector('[data-print-accounts]');
  const accountFilter = accounts.querySelector('input');
  const accountNote = accounts.querySelector('[data-accounts-note]');
  let owners = [];
  let owner = null;
  const key = text => text.trim().normalize('NFC').toLocaleLowerCase('de');
  const name = record => record.name ?? record.label;
  const title = record => name(record) + (record.hasStudentRole && record.classes.length ? ' (' + record.classes.join(', ') + ')' : '');
  function showAccounts() {
    const term = key(accountFilter.value);
    const matches = owners.filter(record => term
      ? key([name(record), ...record.classes].join(' ')).includes(term) : record.isSelf || record.recentProjectSave);
    const list = accounts.querySelector('[data-account-list]');
    list.replaceChildren();
    // The chosen account stays visible while searching for another one.
    for (const record of owners.filter(record => record.userId === owner || matches.includes(record))) {
      const input = radio('account', record.userId);
      input.checked = record.userId === owner;
      input.addEventListener('change', () => { owner = record.userId; void loadFiles(); });
      const same = owners.filter(other => key(title(other)) === key(title(record))).length > 1;
      list.append(element('label', 'sso-group', input, record.isSelf ? 'Eigenes Konto'
        : title(record) + (same ? ' · ' + record.userId.slice(0, 8) : '')));
    }
    accountNote.textContent = !term ? 'Ohne Suche erscheinen Konten mit einer Dateispeicherung in der letzten Stunde.'
      : matches.length ? '' : 'Keine passenden Konten';
  }
  accountFilter.addEventListener('input', showAccounts);
  accountFilter.addEventListener('keydown', event => { if (event.key === 'Enter') event.preventDefault(); });

  // Files, newest first. Further pictures load only on request.
  const files = submit.querySelector('[data-print-files]');
  const more = submit.querySelector('[data-more-files]');
  const note = submit.querySelector('[data-files-note]');
  const PAGE = 12;
  let available = [];
  let serial = 0;
  function showFiles() {
    const shown = files.children.length;
    for (const [index, file] of available.slice(shown, shown + PAGE).entries()) {
      const image = document.createElement('img');
      image.alt = '';
      image.loading = 'lazy';
      watchImage(image);
      image.src = '/store.php?' + new URLSearchParams({_sso_owner: owner, path: file.path, fileName: file.fileName, thumbnail: '1'});
      const saved = document.createElement('time');
      saved.dateTime = new Date(file.savedAt * 1000).toISOString();
      saved.textContent = formatter.format(new Date(file.savedAt * 1000));
      files.append(element('label', 'sso-print-choice', radio('file', String(shown + index)),
        element('span', 'sso-print-thumb', image),
        element('span', 'sso-wrap', element('strong', '', file.fileName),
          ...(file.path ? [element('span', 'sso-print-note', 'Ordner: ' + file.path)] : []),
          element('span', 'sso-print-note', 'Bearbeitet ', saved))));
    }
    more.hidden = files.children.length >= available.length;
  }
  more.addEventListener('click', () => {
    const first = files.children.length;
    showFiles();
    files.children[first]?.querySelector('input').focus();
  });
  async function loadFiles() {
    const turn = ++serial;
    available = [];
    files.replaceChildren();
    more.hidden = true;
    note.textContent = 'Dateien werden geladen …';
    try {
      const result = await (await request('/druck.php?' + new URLSearchParams({files: owner}))).json();
      if (turn !== serial) return;
      available = result.files;
      showFiles();
      note.textContent = result.truncated ? 'Es werden nicht alle Dateien angezeigt.' : available.length ? '' : 'Keine Dateien vorhanden';
    } catch (error) {
      if (turn === serial) note.textContent = describe(error);
    }
  }

  // Load accounts and files only when the form is opened.
  let opened = false;
  async function openForm() {
    if (!container.open || opened) return;
    opened = true;
    try {
      const result = await (await request('/owners.php?cad=1')).json();
      owners = result.owners.filter(record => record.canWrite || 'supervisor' in submit.dataset);
      owner = owners.find(record => record.isSelf).userId;
      accounts.hidden = owners.length < 2;
      showAccounts();
      await loadFiles();
    } catch (error) {
      opened = false;
      note.textContent = describe(error);
    }
  }
  container.addEventListener('toggle', openForm);
  void openForm();

  submit.addEventListener('submit', async event => {
    event.preventDefault();
    const button = submit.querySelector('[type="submit"]');
    if (button.disabled) return;
    const status = document.getElementById('submit-status');
    const choice = available[files.querySelector('input:checked')?.value];
    const body = new URLSearchParams({owner: owner ?? '', path: choice?.path ?? '',
      fileName: choice?.fileName ?? '', comment: submit.elements.comment.value});
    button.disabled = true;
    report(status, 'Wird eingereicht …');
    try {
      await request('/druck.php?action=submit', {method: 'POST', body});
      location.reload();
    } catch (error) {
      report(status, describe(error), 'error');
      button.disabled = false;
    }
  });

  // Queue
  const table = document.querySelector('.sso-print-table tbody');
  if (!table) return;
  const status = document.getElementById('queue-status');
  // One request after the other: a comment saved on leaving its field precedes the click that left it.
  let pending = Promise.resolve();
  const send = (action, job, values) => {
    const result = pending.then(async () => {
      const response = await request('/druck.php?' + new URLSearchParams({action}), {method: 'POST',
        body: new URLSearchParams({id: job.dataset.printJob, version: job.dataset.version, revision: job.dataset.revision, ...values()})});
      if (response.status === 200) job.dataset.version = (await response.json()).version;
    });
    pending = result.catch(() => {});
    return result;
  };

  const placement = () => [...table.rows].map(row => row.dataset.printJob).join();
  let saved = placement();
  async function saveOrder(row) {
    if (placement() === saved) return;
    saved = placement();
    report(status, 'Reihenfolge wird gespeichert …');
    const before = row.nextElementSibling?.dataset.printJob ?? '';
    try {
      await send('move', row, () => ({before}));
      report(status, row.dataset.name + ' steht jetzt auf Platz ' + (row.sectionRowIndex + 1) + '.', 'success');
    } catch (error) {
      report(status, describe(error), 'error');
    }
  }

  const unsaved = new Set();
  window.addEventListener('beforeunload', event => { if (unsaved.size) event.preventDefault(); });

  for (const row of table.rows) {
    const handle = row.querySelector('[data-print-handle]');
    // Pointer events also work on tablets. The neighbours move, so the dragged row keeps the pointer.
    handle.addEventListener('pointerdown', event => {
      if (event.button !== 0) return;
      handle.setPointerCapture(event.pointerId);
      row.classList.add('sso-print-dragging');
    });
    handle.addEventListener('pointermove', event => {
      if (!handle.hasPointerCapture(event.pointerId)) return;
      const middle = other => { const box = other.getBoundingClientRect(); return box.top + box.height / 2; };
      while (row.previousElementSibling && event.clientY < middle(row.previousElementSibling)) row.after(row.previousElementSibling);
      while (row.nextElementSibling && event.clientY > middle(row.nextElementSibling)) row.before(row.nextElementSibling);
      if (event.clientY < 60) scrollBy(0, -12);
      else if (event.clientY > innerHeight - 60) scrollBy(0, 12);
    });
    handle.addEventListener('lostpointercapture', () => {
      row.classList.remove('sso-print-dragging');
      void saveOrder(row);
    });
    handle.addEventListener('keydown', event => {
      const up = event.key === 'ArrowUp';
      if (!up && event.key !== 'ArrowDown') return;
      event.preventDefault();
      const other = up ? row.previousElementSibling : row.nextElementSibling;
      if (!other) return;
      if (up) row.after(other);
      else row.before(other);
      void saveOrder(row);
    });

    const comment = row.querySelector('textarea');
    comment.addEventListener('input', () => unsaved.add(row));
    const saveComment = async () => {
      if (!unsaved.has(row)) return true;
      const text = comment.value;
      try {
        await send('comment', row, () => ({comment: text}));
        if (comment.value === text) unsaved.delete(row);
        report(status, 'Kommentar zu ' + row.dataset.name + ' gespeichert.', 'success');
        return true;
      } catch (error) {
        report(status, describe(error), 'error');
        return false;
      }
    };
    let saving;
    comment.addEventListener('change', () => { saving = saveComment(); });

    const printer = row.querySelector('[data-print-printer]');
    printer.addEventListener('change', async () => {
      const value = printer.value;
      printer.disabled = true;
      try {
        await send('printer', row, () => ({printer: value}));
        row.dataset.printer = value;
        report(status, row.dataset.name + (value ? ' ist jetzt im Drucker ' + value + '.' : ' ist in keinem Drucker mehr.'), 'success');
      } catch (error) {
        printer.value = row.dataset.printer;
        report(status, describe(error), 'error');
      } finally {
        printer.disabled = false;
      }
    });

    for (const button of row.querySelectorAll('[data-print-action]')) {
      button.addEventListener('click', async () => {
        if (button.dataset.confirm && !window.confirm(row.dataset.name + ' ' + button.dataset.confirm)) return;
        button.disabled = true;
        try {
          await saving;
          if (!await saveComment()) return;
          report(status, 'Wird gespeichert …');
          await send(button.dataset.printAction, row, () => ({}));
          history.replaceState(null, '', '#' + row.dataset.printJob);
          location.reload();
        } catch (error) {
          report(status, describe(error), 'error');
        } finally {
          button.disabled = false;
        }
      });
    }
  }

  // After an action the page reloads; return to the row if it is still listed.
  [...table.rows].find(row => '#' + row.dataset.printJob === location.hash)?.focus();
})();
