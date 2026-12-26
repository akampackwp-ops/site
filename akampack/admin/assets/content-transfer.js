(() => {
  'use strict';

  const button = document.querySelector('[data-content-transfer]');
  if (!button) return;

  const form = document.querySelector('main form[data-ajax-save], #menu-html-form, #footer-form');
  if (!form) return;

  const dialog = document.createElement('dialog');
  dialog.className = 'content-transfer-dialog';
  dialog.setAttribute('aria-labelledby', 'content-transfer-title');

  const heading = document.createElement('h2');
  heading.id = 'content-transfer-title';
  heading.textContent = 'انتقال محتوا';

  const paste = document.createElement('textarea');
  paste.className = 'content-transfer-paste';
  paste.rows = 1;
  paste.maxLength = 5242880;
  paste.setAttribute('aria-label', 'کد اصلاح‌شده را اینجا پیست کنید');
  paste.setAttribute('placeholder', 'کد اصلاح‌شده را اینجا پیست کنید…');
  paste.spellcheck = false;
  paste.autocapitalize = 'off';
  paste.dir = 'ltr';

  const status = document.createElement('p');
  status.className = 'content-transfer-status';
  status.setAttribute('role', 'status');
  status.setAttribute('aria-live', 'polite');
  status.textContent = 'کد JSON را برای اصلاح در ChatGPT کپی کنید؛ سپس نسخه اصلاح‌شده را اینجا پیست کنید.';

  const actions = document.createElement('div');
  actions.className = 'content-transfer-actions';
  const copy = document.createElement('button');
  copy.type = 'button';
  copy.className = 'primary';
  copy.textContent = 'کپی JSON محتوای فعلی';
  const close = document.createElement('button');
  close.type = 'button';
  close.textContent = 'بستن';
  const apply = document.createElement('button');
  apply.type = 'button';
  apply.textContent = 'بررسی و اعمال';
  apply.disabled = true;
  actions.append(copy, apply, close);
  dialog.append(heading, paste, status, actions);
  document.body.append(dialog);

  const getFields = () => {
    const type = button.dataset.transferType || form.querySelector('[name="content_type"]')?.value || '';
    const csrf = form.querySelector('[name="csrf"]')?.value || '';
    let id = form.querySelector('[name="public_id"]')?.value || '';
    if (type === 'menu') id = form.querySelector('[name="menu_id"]')?.value || '';
    return { type, csrf, id };
  };

  const reportError = async (response) => {
    const message = await response.text();
    status.textContent = message || 'درخواست انتقال انجام نشد.';
    status.dataset.state = 'error';
  };

  button.addEventListener('click', () => {
    paste.value = '';
    status.textContent = 'کد JSON را برای اصلاح در ChatGPT کپی کنید؛ سپس نسخه اصلاح‌شده را اینجا پیست کنید.';
    delete status.dataset.state;
    if (!dialog.open) dialog.showModal();
    paste.focus();
  });

  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });

  copy.addEventListener('click', async () => {
    const { type, csrf, id } = getFields();
    if (!type || !csrf || ((type === 'page' || type === 'article' || type === 'menu') && (!id || id === '0'))) {
      status.textContent = 'ابتدا این محتوا را ذخیره کنید.';
      status.dataset.state = 'error';
      return;
    }
    copy.disabled = true;
    copy.textContent = 'در حال آماده‌سازی…';
    try {
      const response = await fetch(button.dataset.transferUrl, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
          'Accept': 'application/json',
          'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: new URLSearchParams({
          csrf,
          content_type: type,
          public_id: type === 'page' || type === 'article' ? id : '',
          menu_id: type === 'menu' ? id : ''
        }).toString()
      });
      if (!response.ok) {
        await reportError(response);
        return;
      }
      const json = await response.text();
      if (!json || json.length > 5242880) {
        status.textContent = 'پاسخ JSON خالی یا بزرگ‌تر از حد مجاز است.';
        status.dataset.state = 'error';
        return;
      }
      try {
        await navigator.clipboard.writeText(json);
      } catch (_) {
        const temporary = document.createElement('textarea');
        temporary.value = json;
        temporary.setAttribute('readonly', '');
        temporary.style.position = 'fixed';
        temporary.style.opacity = '0';
        document.body.append(temporary);
        temporary.select();
        const copied = document.execCommand('copy');
        temporary.remove();
        if (!copied) throw new Error('مرورگر اجازه کپی JSON را نداد؛ مجوز کلیپ‌بورد را بررسی کنید.');
      }
      status.textContent = 'JSON محتوای فعلی کپی شد؛ آن را برای اصلاح به ChatGPT بفرستید.';
      status.dataset.state = 'success';
    } catch (error) {
      status.textContent = error instanceof Error ? error.message : 'کپی JSON انجام نشد؛ دسترسی کلیپ‌بورد را بررسی کنید.';
      status.dataset.state = 'error';
    } finally {
      copy.disabled = false;
      copy.textContent = 'کپی JSON محتوای فعلی';
    }
  });

  apply.addEventListener('click', async () => {
    const { type, csrf, id } = getFields();
    const json = paste.value.trim();
    if (!json || !type || !csrf || ((type === 'page' || type === 'article' || type === 'menu') && (!id || id === '0'))) return;
    if (json.length > 5242880) {
      status.textContent = 'حجم کد از پنج مگابایت بیشتر است.';
      status.dataset.state = 'error';
      return;
    }
    apply.disabled = true;
    copy.disabled = true;
    status.textContent = 'در حال اعتبارسنجی و اعمال…';
    try {
      const headers = {
        'Content-Type': 'application/json; charset=UTF-8',
        'X-Kaveh-Operation': 'apply',
        'X-Kaveh-Type': type,
        'X-CSRF-Token': csrf
      };
      if (type === 'page' || type === 'article') headers['X-Kaveh-Public-Id'] = id;
      if (type === 'menu') headers['X-Kaveh-Menu-Id'] = id;
      const response = await fetch(button.dataset.transferUrl, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers,
        body: json
      });
      const message = await response.text();
      if (!response.ok) {
        status.textContent = message || 'کد انتقال معتبر نیست؛ محتوای قبلی بدون تغییر باقی ماند.';
        status.dataset.state = 'error';
        return;
      }
      status.textContent = message || 'کد با موفقیت اعمال شد.';
      status.dataset.state = 'success';
      window.setTimeout(() => window.location.reload(), 700);
    } catch (error) {
      status.textContent = error instanceof Error ? error.message : 'ارتباط با سرور برقرار نشد.';
      status.dataset.state = 'error';
    } finally {
      apply.disabled = paste.value.trim() === '';
      copy.disabled = false;
    }
  });

  paste.addEventListener('input', () => {
    apply.disabled = paste.value.trim() === '';
    status.textContent = paste.value.trim() ? 'کد آماده بررسی است.' : 'کد JSON را برای اصلاح در ChatGPT کپی کنید؛ سپس نسخه اصلاح‌شده را اینجا پیست کنید.';
    delete status.dataset.state;
  });
})();