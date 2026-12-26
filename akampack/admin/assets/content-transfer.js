(() => {
  'use strict';

  const form = document.querySelector('body:is(.page-editor,.article-editor) main form');
  const button = form?.querySelector('[data-content-export]');
  if (!form || !button) return;

  const idField = form.querySelector('input[name="public_id"]');
  const typeField = form.querySelector('input[name="content_type"]');
  const csrfField = form.querySelector('input[name="csrf"]');
  if (!idField || !typeField || !csrfField) return;

  const dialog = document.createElement('dialog');
  dialog.className = 'content-transfer-error-dialog';
  dialog.setAttribute('aria-labelledby', 'content-transfer-error-title');
  const title = document.createElement('h2');
  title.id = 'content-transfer-error-title';
  title.textContent = 'دریافت خروجی انجام نشد';
  const explanation = document.createElement('p');
  explanation.textContent = 'گزارش زیر را می‌توانید کپی کنید و برای بررسی ارسال کنید.';
  const report = document.createElement('textarea');
  report.readOnly = true;
  report.rows = 12;
  report.setAttribute('aria-label', 'گزارش خطای خروجی');
  const actions = document.createElement('div');
  actions.className = 'content-transfer-error-actions';
  const copy = document.createElement('button');
  copy.type = 'button';
  copy.textContent = 'کپی گزارش';
  const close = document.createElement('button');
  close.type = 'button';
  close.textContent = 'بستن';
  actions.append(copy, close);
  dialog.append(title, explanation, report, actions);
  document.body.append(dialog);

  const updateAvailability = () => {
    const available = /^[0-9A-HJKMNP-TV-Z]{26}$/.test(idField.value);
    button.disabled = !available || button.dataset.exporting === '1';
    button.title = available ? 'دریافت خروجی' : 'ابتدا محتوا را ذخیره کنید';
  };

  const showError = (message) => {
    report.value = message || 'گزارش خطای سرور خالی است.';
    if (!dialog.open) dialog.showModal();
    report.focus();
    report.select();
  };

  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });
  copy.addEventListener('click', async () => {
    report.focus();
    report.select();
    try {
      await navigator.clipboard.writeText(report.value);
      copy.textContent = 'کپی شد';
    } catch (_) {
      try {
        document.execCommand('copy');
        copy.textContent = 'کپی شد';
      } catch (_) {
        copy.textContent = 'متن را دستی کپی کنید';
      }
    }
  });

  button.addEventListener('click', async () => {
    if (button.disabled || button.dataset.exporting === '1') return;
    if (!/^[0-9A-HJKMNP-TV-Z]{26}$/.test(idField.value)) {
      showError('این محتوا هنوز ذخیره نشده است. ابتدا آن را ذخیره کنید و دوباره خروجی بگیرید.');
      return;
    }

    button.dataset.exporting = '1';
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    const originalTitle = button.getAttribute('title') || 'دریافت خروجی';
    button.title = 'در حال آماده‌سازی خروجی…';

    try {
      const body = new URLSearchParams({
        csrf: csrfField.value,
        content_type: typeField.value,
        public_id: idField.value
      });
      const response = await fetch(button.dataset.exportUrl, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
          'Accept': 'application/json, application/octet-stream',
          'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: body.toString()
      });

      if (!response.ok) {
        const errorText = await response.text();
        showError(errorText || 'سرور نتوانست فایل خروجی را آماده کند.');
        return;
      }

      const file = await response.blob();
      if (!file.size || !file.type.includes('application/json')) {
        const responseText = await file.text();
        showError(responseText || 'پاسخ دانلود معتبر نیست؛ دوباره تلاش کنید.');
        return;
      }

      const disposition = response.headers.get('Content-Disposition') || '';
      const match = disposition.match(/filename="([a-zA-Z0-9._-]+\.json)"/i);
      const safeFallback = 'kaveh-' + typeField.value + '-' + idField.value + '.json';
      const filename = match ? match[1] : safeFallback;
      const objectUrl = URL.createObjectURL(file);
      const link = document.createElement('a');
      link.href = objectUrl;
      link.download = filename;
      link.hidden = true;
      document.body.append(link);
      link.click();
      link.remove();
      window.setTimeout(() => URL.revokeObjectURL(objectUrl), 30000);
    } catch (error) {
      showError(error instanceof Error ? error.message : 'ارتباط با سرور برقرار نشد؛ اتصال و نشست کاربری را بررسی کنید.');
    } finally {
      delete button.dataset.exporting;
      button.removeAttribute('aria-busy');
      button.title = originalTitle;
      updateAvailability();
    }
  });

  document.addEventListener('cms:content-saved', updateAvailability);
  updateAvailability();
})();
