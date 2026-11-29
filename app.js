'use strict';
for (const form of document.querySelectorAll('form[data-submit]')) {
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = form.querySelector('button');
    if (button.disabled) return;
    const error = form.querySelector('.form-error');
    error.hidden = true;
    button.disabled = true;
    try {
      const response = await fetch(form.getAttribute('action'), {
        method: 'POST',
        body: new FormData(form),
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || 'The request failed.');
      window.location.assign(result.redirect);
    } catch (problem) {
      error.textContent = problem.message || 'Connection interrupted. Retry this form.';
      error.hidden = false;
      button.disabled = false;
    }
  });
}
for (const button of document.querySelectorAll('.print-trigger'))
  button.addEventListener('click', () => window.print());
for (const element of document.querySelectorAll('[data-qr]')) {
  const qr = qrcode(0, 'M');
  qr.addData(element.dataset.qr);
  qr.make();
  element.innerHTML = qr.createSvgTag({ cellSize: 3, margin: 12, scalable: true });
  element.querySelector('svg').setAttribute('aria-label', 'QR link to the asset record');
}
for (const filter of document.querySelectorAll('[data-filter]')) {
  filter.addEventListener('input', () => {
    const query = filter.value.toLowerCase();
    for (const item of filter.closest('fieldset').querySelectorAll('.pick'))
      item.hidden = !item.textContent.toLowerCase().includes(query);
  });
}
for (const input of document.querySelectorAll('[data-scan]')) {
  input.addEventListener('change', () => {
    // USB scanners may emit the complete label URL.
    const match = [...input.list.options].find((option) => option.dataset.url === input.value.trim());
    if (match) input.value = match.value;
  });
}

for (const list of document.querySelectorAll('[data-search-list]')) {
  const controls = list.querySelector('.list-search');
  const input = controls.querySelector('input');
  const rows = [...list.querySelectorAll('tbody tr')];
  controls.hidden = false;
  input.addEventListener('input', () => {
    const term = input.value.trim().toLowerCase();
    for (const row of rows) row.hidden = !row.textContent.toLowerCase().includes(term);
    list.querySelector('[data-empty-search]').hidden = rows.some(row => !row.hidden);
  });
}

// Live dashboard: re-fetch this page every 30 s and swap in the [data-live] sections.
// Skips a refresh while the tab is hidden or the user is working inside a section.
const liveStatus = document.querySelector('[data-live-status]');
if (liveStatus) {
  const refresh = async () => {
    if (document.hidden) return;
    try {
      const response = await fetch(window.location.href, {
        headers: { 'X-Live-Refresh': '1' },
        credentials: 'same-origin',
      });
      const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
      if (!response.ok || !fresh.querySelector('[data-live-status]')) {
        // Signed out or session expired: stop polling and show the real page state.
        clearInterval(timer);
        liveStatus.textContent = 'Live updates paused · reload the page';
        return;
      }
      for (const section of document.querySelectorAll('[data-live]')) {
        const next = fresh.querySelector(`[data-live="${section.dataset.live}"]`);
        if (next && !section.contains(document.activeElement)) section.replaceWith(next);
      }
      liveStatus.textContent = fresh.querySelector('[data-live-status]').textContent;
    } catch {
      liveStatus.textContent = 'Live updates interrupted · retrying';
    }
  };
  const timer = setInterval(refresh, 30000);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) refresh();
  });
}
