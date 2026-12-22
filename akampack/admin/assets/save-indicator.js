(() => {
  'use strict';

  const selector = '[data-save-indicator]';
  const states = ['idle', 'saving', 'success', 'error'];

  function ensureIndicator(button) {
    if (!(button instanceof HTMLButtonElement)) return null;
    let indicator = button.querySelector(':scope > .save-indicator');
    if (!indicator) {
      indicator = document.createElement('span');
      indicator.className = 'save-indicator';
      indicator.setAttribute('aria-hidden', 'true');
      button.appendChild(indicator);
    }
    if (!button.dataset.saveState) button.dataset.saveState = 'idle';
    return indicator;
  }

  function setState(button, state, message = '') {
    if (!(button instanceof HTMLButtonElement) || !states.includes(state)) return;
    ensureIndicator(button);
    button.dataset.saveState = state;
    button.classList.toggle('is-saving', state === 'saving');
    button.classList.toggle('is-saved', state === 'success');
    button.classList.toggle('has-save-error', state === 'error');
    const labels = {
      idle: '',
      saving: 'در حال ذخیره',
      success: 'ذخیره شد',
      error: 'ذخیره ناموفق بود'
    };
    button.setAttribute('aria-label', labels[state] || button.textContent.trim());
    if (state === 'idle') button.removeAttribute('aria-label');
    if (message) button.title = message;
    else button.removeAttribute('title');
  }

  function scan(root) {
    if (root instanceof Element && root.matches(selector)) ensureIndicator(root);
    if (root && typeof root.querySelectorAll === 'function') {
      root.querySelectorAll(selector).forEach(ensureIndicator);
    }
  }

  window.cmsAdminSaveState = setState;
  document.addEventListener('DOMContentLoaded', () => scan(document));
  if (document.readyState !== 'loading') scan(document);

  const observer = new MutationObserver((records) => {
    records.forEach((record) => record.addedNodes.forEach((node) => {
      if (node instanceof Element) scan(node);
    }));
  });
  observer.observe(document.documentElement, { childList: true, subtree: true });

  document.addEventListener('cms:save-state', (event) => {
    const detail = event.detail || {};
    setState(detail.button, detail.state, detail.message || '');
  });
})();