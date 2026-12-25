(() => {
  'use strict';

  const eye = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
  const eyeOff = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m3 3 18 18"></path><path d="M10.6 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a17 17 0 0 1-3.1 3.8M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7c1.4 0 2.7-.4 3.8-1"></path><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"></path></svg>';

  function positionPasswordEye(input, wrapper, toggle) {
    wrapper.style.setProperty('position', 'relative', 'important');
    wrapper.style.setProperty('display', 'block', 'important');
    wrapper.style.setProperty('width', '100%', 'important');
    wrapper.style.setProperty('min-width', '0', 'important');
    wrapper.style.setProperty('direction', 'ltr', 'important');
    input.style.setProperty('box-sizing', 'border-box', 'important');
    input.style.setProperty('display', 'block', 'important');
    input.style.setProperty('width', '100%', 'important');
    input.style.setProperty('min-width', '0', 'important');
    input.style.setProperty('padding-right', '48px', 'important');
    input.style.setProperty('padding-left', '12px', 'important');
    toggle.type = 'button';
    toggle.style.setProperty('position', 'absolute', 'important');
    toggle.style.setProperty('top', '0', 'important');
    toggle.style.removeProperty('inset-inline');
    toggle.style.removeProperty('inset-inline-start');
    toggle.style.removeProperty('inset-inline-end');
    toggle.style.setProperty('right', '4px', 'important');
    toggle.style.setProperty('left', 'auto', 'important');
    toggle.style.setProperty('z-index', '5', 'important');
    toggle.style.setProperty('display', 'grid', 'important');
    toggle.style.setProperty('place-items', 'center', 'important');
    toggle.style.setProperty('width', '36px', 'important');
    toggle.style.setProperty('min-width', '36px', 'important');
    toggle.style.setProperty('height', '100%', 'important');
    toggle.style.setProperty('margin', '0', 'important');
  }

  async function revealSavedSecret(input, toggle) {
    const form = input.closest('form');
    const csrf = form?.querySelector('input[name="csrf"]')?.value || '';
    if (!csrf) throw new Error('نشست امنیتی فرم پیدا نشد؛ صفحه را تازه‌سازی کن.');
    const body = new FormData();
    body.set('csrf', csrf);
    body.set('action', 'reveal_integration_secret');
    body.set('secret_kind', input.dataset.secretReveal);
    toggle.disabled = true;
    try {
      const endpoint = new URL(window.location.href);
      endpoint.search = '';
      endpoint.hash = '';
      const response = await fetch(endpoint.toString(), {
        method: 'POST',
        body,
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          'Accept': 'application/json'
        }
      });
      const responseText = await response.text();
      let result;
      try {
        result = JSON.parse(responseText);
      } catch {
        throw new Error('سرور به‌جای پاسخ امن JSON، صفحه HTML برگرداند. صفحه تنظیمات را تازه‌سازی کن و دوباره امتحان کن.');
      }
      if (!response.ok || result.ok !== true || typeof result.secret !== 'string' || result.secret === '') {
        throw new Error(result.message || 'رمز ذخیره‌شده دریافت نشد.');
      }
      input.value = result.secret;
      input.dataset.loadedStoredSecret = '1';
      input.placeholder = '';
    } finally {
      toggle.disabled = false;
    }
  }

  function bindPasswordEye(input, toggle) {
    if (toggle.dataset.passwordToggleBound === '1') return;
    toggle.dataset.passwordToggleBound = '1';
    toggle.addEventListener('click', async (event) => {
      event.preventDefault();
      event.stopPropagation();
      if (input.type === 'password') {
        try {
          if (input.value === '' && input.dataset.secretReveal && input.dataset.loadedStoredSecret !== '1') {
            await revealSavedSecret(input, toggle);
          }
          input.type = 'text';
          toggle.innerHTML = eyeOff;
          toggle.setAttribute('aria-label', 'مخفی‌کردن گذرواژه');
          toggle.setAttribute('aria-pressed', 'true');
        } catch (error) {
          window.alert(error instanceof Error ? error.message : 'نمایش رمز انجام نشد.');
        }
      } else {
        input.type = 'password';
        toggle.innerHTML = eye;
        toggle.setAttribute('aria-label', 'نمایش گذرواژه');
        toggle.setAttribute('aria-pressed', 'false');
        if (input.dataset.loadedStoredSecret === '1') {
          input.value = '';
          input.placeholder = input.dataset.maskedPlaceholder || '••••••••••••••••';
          delete input.dataset.loadedStoredSecret;
        }
      }
      input.focus({ preventScroll: true });
    });
  }

  function enhancePasswordFields(root) {
    (root || document).querySelectorAll('input[type="password"]').forEach((input) => {
      if (input.dataset.maskedPlaceholder === undefined) input.dataset.maskedPlaceholder = input.placeholder;
      let wrapper = input.closest('.password-control');
      let toggle = wrapper?.querySelector('button.password-visibility');
      if (!wrapper) {
        wrapper = document.createElement('span');
        wrapper.className = 'password-control';
        input.parentNode.insertBefore(wrapper, input);
        wrapper.appendChild(input);
      }
      if (!toggle) {
        toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'password-visibility';
        toggle.setAttribute('aria-label', 'نمایش گذرواژه');
        toggle.setAttribute('aria-pressed', 'false');
        toggle.innerHTML = eye;
        wrapper.appendChild(toggle);
      }
      bindPasswordEye(input, toggle);
      positionPasswordEye(input, wrapper, toggle);
      input.dataset.visibilityReady = '1';
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => enhancePasswordFields());
  } else {
    enhancePasswordFields();
  }

  const observer = new MutationObserver((records) => {
    for (const record of records) {
      for (const node of record.addedNodes) {
        if (node.nodeType === Node.ELEMENT_NODE) enhancePasswordFields(node);
      }
    }
  });
  observer.observe(document.documentElement, { childList: true, subtree: true });
})();