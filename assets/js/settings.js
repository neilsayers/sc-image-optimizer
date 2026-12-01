(function () {
  const table = document.querySelector('[data-scio-repeater]');
  const template = document.querySelector('[data-scio-template]');

  if (!table || !template) {
    return;
  }

  const rows = table.querySelector('[data-scio-rows]');
  let next = rows.querySelectorAll('[data-scio-row]').length;

  document.querySelector('[data-scio-add]').addEventListener('click', () => {
    const html = template.innerHTML.replaceAll('__INDEX__', String(next++));
    rows.insertAdjacentHTML('beforeend', html);
    rows.lastElementChild.querySelector('input[type="text"]').focus();
  });

  rows.addEventListener('click', (event) => {
    const button = event.target.closest('[data-scio-remove]');

    if (button) {
      button.closest('[data-scio-row]').remove();
    }
  });
})();

(function () {
  const button = document.querySelector('[data-scio-regenerate]');

  if (!button) {
    return;
  }

  const progress = document.querySelector('[data-scio-progress]');
  const bar = document.querySelector('[data-scio-bar]');
  const status = document.querySelector('[data-scio-status]');
  const log = document.querySelector('[data-scio-log]');

  // POST one step to the server. Never throws away what went wrong: a
  // non-JSON body (gateway timeout page, PHP error page) is reported as
  // its HTTP status plus the start of the text, not a JSON parse error.
  async function call(params) {
    const body = new FormData();
    body.append('action', button.dataset.action);
    body.append('nonce', button.dataset.nonce);
    Object.entries(params).forEach(([key, value]) => body.append(key, String(value)));

    const response = await fetch(button.dataset.url, { method: 'POST', body, credentials: 'same-origin' });
    const text = await response.text();
    let json;

    try {
      json = JSON.parse(text);
    } catch (e) {
      const snippet = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 120);
      throw new Error(`HTTP ${response.status}, not JSON${snippet ? ` ("${snippet}")` : ''}`);
    }

    if (!json.success) {
      throw new Error(json.data?.message || `HTTP ${response.status}: request failed`);
    }

    return json.data;
  }

  function addLine(text, ok) {
    const line = document.createElement('li');
    line.textContent = (ok ? '✓ ' : '✗ ') + text;
    line.className = ok ? 'is-ok' : 'is-error';
    log.appendChild(line);
    log.scrollTop = log.scrollHeight;
  }

  button.addEventListener('click', async () => {
    button.disabled = true;
    progress.hidden = false;
    log.textContent = '';
    status.textContent = 'Finding images…';
    bar.style.width = '0%';

    let items;

    try {
      items = (await call({ step: 'list' })).items;
    } catch (error) {
      status.textContent = `Couldn't list images: ${error.message}`;
      button.disabled = false;
      return;
    }

    const failed = [];

    for (let i = 0; i < items.length; i++) {
      const item = items[i];
      status.textContent = `Regenerating ${i + 1} of ${items.length}…`;
      const started = performance.now();
      let lastError = null;

      // One retry for transient failures (gateway hiccup), then skip.
      for (let attempt = 0; attempt < 2; attempt++) {
        try {
          await call({ step: 'one', id: item.id });
          lastError = null;
          break;
        } catch (error) {
          lastError = error;
        }
      }

      const seconds = ((performance.now() - started) / 1000).toFixed(1);

      if (lastError) {
        failed.push(item);
        addLine(`${item.name} (#${item.id}) — skipped: ${lastError.message}`, false);
      } else {
        addLine(`${item.name} (#${item.id}) — ${seconds}s`, true);
      }

      bar.style.width = Math.round(((i + 1) / items.length) * 100) + '%';
    }

    status.textContent = `Done — ${items.length - failed.length} of ${items.length} regenerated`
      + (failed.length ? `, ${failed.length} skipped (see the log above; re-run to retry them).` : '.');
    button.disabled = false;
  });
})();
