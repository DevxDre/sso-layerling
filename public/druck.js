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

  for (const image of document.querySelectorAll('.sso-print-thumb img')) {
    const missing = () => image.replaceWith('Keine Vorschau');
    if (image.complete && image.naturalWidth === 0) missing();
    else image.addEventListener('error', missing);
  }

  // Submission
  const submit = document.getElementById('submit-print');
  const files = submit.querySelector('[data-print-files]');
  const note = submit.querySelector('[data-files-note]');
  const container = submit.closest('details');
  let serial = 0;
  async function loadFiles() {
    const turn = ++serial;
    files.disabled = true;
    files.replaceChildren(new Option('Dateien werden geladen …', ''));
    note.textContent = '';
    try {
      const result = await (await request('/druck.php?' + new URLSearchParams({files: submit.elements.owner.value}))).json();
      if (turn !== serial) return;
      files.replaceChildren(new Option(result.files.length ? 'Bitte wählen' : 'Keine Dateien vorhanden', ''));
      result.files.forEach((file, index) => {
        const option = new Option((file.path ? file.path + '/' : '') + file.fileName, String(index + 1));
        option.dataset.path = file.path;
        option.dataset.fileName = file.fileName;
        files.append(option);
      });
      files.disabled = result.files.length === 0;
      if (result.truncated) note.textContent = 'Es werden nicht alle Dateien angezeigt.';
    } catch (error) {
      if (turn !== serial) return;
      files.replaceChildren(new Option('Nicht verfügbar', ''));
      note.textContent = describe(error);
    }
  }
  // Load the files only when the form is opened.
  const openForm = () => { if (container.open && serial === 0) void loadFiles(); };
  container.addEventListener('toggle', openForm);
  submit.elements.owner.addEventListener('change', loadFiles);
  openForm();

  submit.addEventListener('submit', async event => {
    event.preventDefault();
    const button = submit.querySelector('[type="submit"]');
    if (button.disabled) return;
    const status = document.getElementById('submit-status');
    const choice = files.selectedOptions[0];
    const body = new URLSearchParams({owner: submit.elements.owner.value, path: choice.dataset.path ?? '',
      fileName: choice.dataset.fileName ?? '', comment: submit.elements.comment.value});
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
    const result = pending.then(() => request('/druck.php?' + new URLSearchParams({action}), {method: 'POST',
      body: new URLSearchParams({id: job.dataset.printJob, version: job.dataset.version, revision: job.dataset.revision, ...values()})}));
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
        const {version} = await (await send('comment', row, () => ({comment: text}))).json();
        row.dataset.version = version;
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
