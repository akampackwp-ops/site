(() => {
  'use strict';

  document.querySelectorAll('form').forEach((form) => {
    if (form.dataset.confirmMessage) {
      form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirmMessage)) {
          event.preventDefault();
          event.stopImmediatePropagation();
        }
      });
    }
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
        // Do not use the form.action property when the form has no explicit action:
        // it can resolve against a <base> URL and post outside the CMS subdirectory.
        const explicitAction = form.getAttribute('action');
        const requestUrl = explicitAction && explicitAction.trim() !== ''
          ? new URL(explicitAction, window.location.href).href
          : window.location.pathname + window.location.search;
        const response = await fetch(requestUrl, {
          method: 'POST',
          body: data,
          credentials: 'same-origin',
          cache: 'no-store',
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        });
        let result;
        const responseText = await response.text();
        try { result = JSON.parse(responseText.replace(/^\uFEFF/, '').trim()); }
        catch (_) {
          const preview = responseText.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180);
          const detail = preview ? ' ' + preview : '';
          throw new Error('پاسخ سرور JSON معتبر نیست (HTTP ' + response.status + ').' + detail);
        }
        if (result && result.cloudflare_status && typeof result.cloudflare_status === 'object') {
          const status = result.cloudflare_status;
          const badge = document.querySelector('[data-cloudflare-status]');
          if (badge) {
            const connected = status.connected === true;
            const reachable = status.reachable === true;
            badge.classList.toggle('is-connected', connected);
            badge.classList.toggle('is-warning', !connected && reachable);
            badge.classList.toggle('is-disconnected', !connected && !reachable);
            const title = badge.querySelector('strong');
            const detail = badge.querySelector('span:not(.status-dot)');
            if (title) title.textContent = connected
              ? 'اتصال و احراز هویت تأیید شد'
              : (reachable ? 'Worker در دسترس است؛ احراز هویت ناموفق' : 'عدم دسترسی به Worker');
            if (detail) detail.textContent = typeof status.message === 'string' ? status.message : '';
          }
        }
        if (!response.ok || !result || result.ok !== true) {
          throw new Error(typeof result?.message === 'string' ? result.message : 'ذخیره تنظیمات انجام نشد.');
        }
        if (result.deleted === true) {
          form.closest('tr')?.remove();
        }
        if (Array.isArray(result.ids) && result.ids.length) {
          result.ids.forEach((id) => {
            const row = Array.from(form.querySelectorAll('[data-select-item]'))
              .find((checkbox) => checkbox.value === String(id))?.closest('tr');
            row?.remove();
          });
        }
        if (form.dataset.maintenanceAction) {
          const status = document.querySelector('[data-maintenance-status]');
          if (status) {
            let message = result.message || 'عملیات نگهداری انجام شد.';
            if (result.summary && typeof result.summary === 'object') {
              const number = value => new Intl.NumberFormat('fa-IR').format(Number(value) || 0);
              message += ' | پردازش: ' + number(result.summary.processed)
                + '، فایل حذف‌شده: ' + number(result.summary.deleted_files)
                + '، موارد قفل‌شده: ' + number(result.summary.skipped)
                + '، باقی‌مانده: ' + number(result.summary.remaining);
            } else if (Number.isInteger(result.tables_checked)) {
              message += ' (' + new Intl.NumberFormat('fa-IR').format(result.tables_checked) + ' جدول)';
            }
            if (result.module_purge && typeof result.module_purge === 'object') {
              const number = value => new Intl.NumberFormat('fa-IR').format(Number(value) || 0);
              message += ' | جدول خالی‌شده: ' + number(result.module_purge.tables_cleared)
                + '، فایل حذف‌شده: ' + number(result.module_purge.files_deleted)
                + '، سابقه مصرف حذف‌شده: ' + number(result.module_purge.usage_records_deleted);
            }
            status.textContent = message;
            status.hidden = false;
          }
          if (form.dataset.maintenanceAction === 'create_backup') {
            try {
              const page = await fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' });
              if (page.ok) {
                const markup = await page.text();
                const parsed = new DOMParser().parseFromString(markup, 'text/html');
                const current = document.querySelector('[data-backup-list], [data-backup-empty]');
                const next = parsed.querySelector('[data-backup-list], [data-backup-empty]');
                if (current && next) current.replaceWith(next);
                else if (current && !next) current.remove();
                else if (!current && next) form.closest('.maintenance-panel')?.append(next);
              }
            } catch (_) { /* The successful backup remains available even if list refresh fails. */ }
          }
        }
        if (typeof result.module_status === 'string' && form.hasAttribute('data-module-lifecycle')) {
          const card = form.closest('.card');
          const statusLine = card?.querySelector('[data-module-status]');
          const labels = { active: 'فعال', inactive: 'غیرفعال', not_installed: 'نصب‌نشده', invalid: 'نامعتبر' };
          if (statusLine) statusLine.textContent = 'وضعیت: ' + (labels[result.module_status] || 'نامشخص');
          const lifecycleButton = form.querySelector('button[name="action"]:not([value="repair_schema"])');
          if (lifecycleButton) {
            if (result.module_status === 'active') {
              lifecycleButton.name = 'action';
              lifecycleButton.value = 'deactivate';
              lifecycleButton.textContent = 'غیرفعال‌سازی';
            } else if (result.module_status === 'inactive') {
              lifecycleButton.name = 'action';
              lifecycleButton.value = 'activate';
              lifecycleButton.textContent = 'فعال‌سازی';
            } else if (result.module_status === 'not_installed') {
              lifecycleButton.name = 'action';
              lifecycleButton.value = 'install';
              lifecycleButton.textContent = 'نصب';
            }
          }
        }
        if (Number.isInteger(Number(result.category_id)) && Number(result.category_id) > 0 && form.classList.contains('category-form')) {
          const idField = form.querySelector('input[name="category_id"]');
          if (idField) idField.value = String(result.category_id);
          const heading = form.querySelector('h2');
          if (heading) heading.textContent = 'ویرایش دسته‌بندی';
          const saveButton = form.querySelector('button[data-save-indicator]');
          if (saveButton) saveButton.textContent = 'ذخیره تغییرات';
          const tableBody = document.querySelector('.category-table-wrap tbody');
          if (tableBody) {
            try {
              const page = await fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' });
              const markup = await page.text();
              const nextBody = new DOMParser().parseFromString(markup, 'text/html').querySelector('.category-table-wrap tbody');
              if (nextBody) tableBody.replaceWith(nextBody);
            } catch (_) { /* Keep the saved form state if the table refresh fails. */ }
          }
        }
        if (result.status === 'active' || result.status === 'disabled') {
          const row = form.closest('tr');
          const statusCell = row?.querySelector('td.status, td.disabled');
          const statusField = form.querySelector('input[name="status"]');
          if (statusCell) {
            statusCell.className = result.status === 'active' ? 'status' : 'disabled';
            statusCell.textContent = result.status === 'active' ? 'فعال' : 'غیرفعال';
          }
          if (statusField) statusField.value = result.status === 'active' ? 'disabled' : 'active';
          if (submitter) {
            submitter.textContent = result.status === 'active' ? 'غیرفعال‌کردن' : 'فعال‌کردن';
            const username = row?.querySelector('th')?.textContent?.trim() || '';
            submitter.setAttribute('aria-label', (result.status === 'active' ? 'غیرفعال‌کردن حساب ' : 'فعال‌کردن حساب ') + username);
          }
        }
        if (form.classList.contains('github-retry-form')) {
          const status = document.querySelector('[data-github-ajax-status]');
          if (status) {
            status.textContent = result.message || 'عملیات صف GitHub انجام شد.';
            status.hidden = false;
          }
          try {
            const page = await fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' });
            if (page.ok) {
              const markup = await page.text();
              const parsed = new DOMParser().parseFromString(markup, 'text/html');
              const currentCard = document.querySelector('.github-card-wide');
              const nextCard = parsed.querySelector('.github-card-wide');
              if (currentCard && nextCard) currentCard.replaceWith(nextCard);
            }
          } catch (_) { /* Keep the successful action feedback if the list refresh fails. */ }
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