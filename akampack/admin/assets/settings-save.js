(() => {
  'use strict';

  document.querySelectorAll('form').forEach((form) => {
    const buttons = Array.from(form.querySelectorAll('button[type="submit"][data-save-indicator]'));
    if (!buttons.length) return;
    let pending = false;

    form.addEventListener('submit', async (event) => {
      const submitter = event.submitter instanceof HTMLButtonElement ? event.submitter : buttons[0];
      if (!buttons.includes(submitter)) return;
      event.preventDefault();
      if (pending) return;
      pending = true;
      buttons.forEach((button) => { button.disabled = true; });
      window.cmsAdminSaveState?.(submitter, 'saving');

      try {
        const data = new FormData(form);
        if (submitter.name) data.set(submitter.name, submitter.value);
        const response = await fetch(form.action || window.location.href, {
          method: 'POST',
          body: data,
          credentials: 'same-origin',
          cache: 'no-store',
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        });
        let result;
        try { result = await response.json(); }
        catch (_) { throw new Error('پاسخ سرور قابل پردازش نیست.'); }
        if (!response.ok || !result || result.ok !== true) {
          throw new Error(typeof result?.message === 'string' ? result.message : 'ذخیره تنظیمات انجام نشد.');
        }
        if (typeof result.csrf === 'string') {
          document.querySelectorAll('input[name="csrf"]').forEach((field) => { field.value = result.csrf; });
        }
        window.cmsAdminSaveState?.(submitter, 'success');
        window.setTimeout(() => {
          if (submitter.dataset.saveState === 'success') window.cmsAdminSaveState?.(submitter, 'idle');
        }, 3200);
      } catch (error) {
        window.cmsAdminSaveState?.(submitter, 'error', error instanceof Error ? error.message : 'ارتباط با سرور برقرار نشد.');
      } finally {
        buttons.forEach((button) => { button.disabled = false; });
        pending = false;
      }
    });
  });
})();