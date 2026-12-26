(() => {
  'use strict';

  const button = document.querySelector('[data-content-transfer]');
  if (!button) return;

  const form = document.querySelector('main form[data-ajax-save], #menu-html-form, #footer-form');
  if (!form) return;

  const host = document.createElement('span');
  host.className = 'page-tool editor-tool-panel-host';
  button.parentNode.insertBefore(host, button);
  host.append(button);
  const panel = document.createElement('section');
  panel.className = 'page-tool-popover content-transfer-panel';
  panel.hidden = true;
  panel.setAttribute('aria-labelledby', 'content-transfer-title');

  const heading = document.createElement('h2');
  heading.id = 'content-transfer-title';
  heading.textContent = 'انتقال محتوا';

  const paste = document.createElement('textarea');
  paste.className = 'content-transfer-paste';
  paste.rows = 1;
  paste.maxLength = 5242880;
  paste.setAttribute('aria-label', 'کد JSON اصلاح‌شده');
  paste.spellcheck = false;
  paste.autocapitalize = 'off';
  paste.dir = 'ltr';

  const status = document.createElement('p');
  status.className = 'content-transfer-status';
  status.setAttribute('role', 'status');
  status.setAttribute('aria-live', 'polite');

  const actions = document.createElement('div');
  actions.className = 'content-transfer-actions';
  const copy = document.createElement('button');
  copy.type = 'button';
  copy.className = 'transfer-button transfer-copy';
  const copyLabel = document.createElement('span');
  copyLabel.textContent = 'کپی محتوا';
  const copiedMark = document.createElement('span');
  copiedMark.className = 'transfer-copy-check';
  copiedMark.setAttribute('aria-hidden', 'true');
  copiedMark.textContent = '✓';
  copiedMark.hidden = true;
  copy.append(copyLabel, copiedMark);
  const apply = document.createElement('button');
  apply.type = 'button';
  apply.className = 'transfer-button transfer-apply';
  apply.textContent = 'پیش‌نمایش موقت';
  apply.disabled = true;
  actions.append(copy, apply);
  panel.append(heading, paste, status, actions);
  host.append(panel);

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

  const positionPanel = () => {
    if (panel.hidden) return;
    const rect = button.getBoundingClientRect();
    const width = Math.min(390, window.innerWidth - 28);
    panel.classList.add('is-toolbar-positioned');
    panel.style.width = width + 'px';
    panel.style.setProperty('left', Math.max(14, Math.min(window.innerWidth - width - 14, rect.left + rect.width / 2 - width / 2)) + 'px', 'important');
    panel.style.setProperty('top', (rect.bottom + 10) + 'px', 'important');
    panel.style.setProperty('--popover-arrow-left', Math.max(12, Math.min(width - 12, rect.left + rect.width / 2 - parseFloat(panel.style.left))) + 'px');
  };
  button.addEventListener('click', () => {
    paste.value = '';
    status.textContent = '';
    delete status.dataset.state;
    const opening = panel.hidden;
    document.querySelectorAll('.editor-tool-panel-host > [class$="-panel"]:not([hidden])').forEach((openPanel) => { openPanel.hidden = true; openPanel.classList.remove('is-toolbar-positioned'); });
    panel.hidden = !opening;
    if (!panel.hidden) { positionPanel(); paste.focus(); }
  });
  window.addEventListener('resize', positionPanel);
  window.addEventListener('scroll', positionPanel, true);
  document.addEventListener('click', (event) => { if (!host.contains(event.target)) { panel.hidden = true; panel.classList.remove('is-toolbar-positioned'); } });


  copy.addEventListener('click', async () => {
    const { type, csrf, id } = getFields();
    if (!type || !csrf || ((type === 'page' || type === 'article' || type === 'menu') && (!id || id === '0'))) {
      status.textContent = 'ابتدا این محتوا را ذخیره کنید.';
      status.dataset.state = 'error';
      return;
    }
    copy.disabled = true;
    copy.classList.remove('is-copied');
    copiedMark.hidden = true;
    copyLabel.textContent = 'در حال آماده‌سازی…';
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
      const responseType = (response.headers.get('content-type') || '').toLowerCase();
      if (!responseType.includes('application/json')) {
        const responseText = await response.text();
        throw new Error(responseText.trim() || 'سرور به‌جای فایل JSON، پاسخ نامعتبر فرستاد؛ چیزی کپی نشد.');
      }
      const json = await response.text();
      if (!json || json.length > 5242880) {
        throw new Error('پاسخ JSON خالی یا بزرگ‌تر از حد مجاز است؛ چیزی کپی نشد.');
      }
      let parsed;
      try {
        parsed = JSON.parse(json);
      } catch (_) {
        throw new Error('پاسخ سرور JSON معتبر نیست؛ چیزی کپی نشد.');
      }
      if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
        throw new Error('ساختار خروجی JSON معتبر نیست؛ چیزی کپی نشد.');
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
      copy.classList.add('is-copied');
      copiedMark.hidden = false;
      copyLabel.textContent = 'کپی محتوا';
      status.textContent = 'JSON محتوای فعلی کپی شد؛ آن را برای اصلاح به ChatGPT بفرستید.';
      status.dataset.state = 'success';
    } catch (error) {
      status.textContent = error instanceof Error ? error.message : 'کپی JSON انجام نشد؛ دسترسی کلیپ‌بورد را بررسی کنید.';
      status.dataset.state = 'error';
    } finally {
      copy.disabled = false;
      if (!copy.classList.contains('is-copied')) copyLabel.textContent = 'کپی محتوا';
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
    status.textContent = 'در حال اعتبارسنجی و آماده‌سازی پیش‌نمایش…';
    try {
      const headers = {
        'Content-Type': 'application/json; charset=UTF-8',
        'X-Kaveh-Operation': 'preview',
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
      let result = null;
      try { result = JSON.parse(message); } catch (_) {}
      if (!response.ok) {
        status.textContent = result?.report || result?.message || message || 'کد انتقال معتبر نیست؛ محتوای ذخیره‌شده بدون تغییر باقی ماند.';
        status.dataset.state = 'error';
        return;
      }
      if (!result) throw new Error('پاسخ پیش‌نمایش معتبر نیست.');
      if (!result || result.ok !== true || !result.preview) throw new Error(result?.report || 'پیش‌نمایش معتبر نیست.');
      const preview = result.preview;
      if (type === 'page' || type === 'article') {
        const metadata = preview.metadata || {};
        const source = form.querySelector('[name="source_json"]');
        if (!source || !preview.document || typeof preview.document !== 'object') throw new Error('ساختار محتوای پیش‌نمایش کامل نیست.');
        source.value = JSON.stringify(preview.document);
        for (const key of ['title','slug','excerpt','seo_keyword','seo_title','seo_description','robots']) {
          const fieldName = key === 'robots' ? 'transfer_robots' : key;
          const field = form.querySelector('[name="' + fieldName + '"]');
          if (field && (typeof metadata[key] === 'string' || (key === 'robots' && metadata[key] === null))) {
            field.value = typeof metadata[key] === 'string' ? metadata[key] : '';
            field.dispatchEvent(new Event('input', { bubbles: true }));
          }
        }
        if (type === 'article') {
          const publicationDate = form.querySelector('[name="published_at"]');
          if (publicationDate && typeof preview.published_at_local === 'string') {
            publicationDate.value = preview.published_at_local;
            publicationDate.dispatchEvent(new Event('input', { bubbles: true }));
          }
        }
        form.querySelectorAll('[name="category_ids[]"]').forEach((field) => {
          field.checked = Array.isArray(preview.category_ids) && preview.category_ids.includes(Number(field.value));
        });
        const rich = form.querySelector('[data-rich-editor]');
        const htmlSource = form.querySelector('[data-html-source]');
        if (rich && htmlSource) {
          const html = typeof preview.html === 'string' ? preview.html : '';
          htmlSource.value = html;
          rich.innerHTML = html;
          rich.dispatchEvent(new Event('input', { bubbles: true }));
        }
        source.dispatchEvent(new Event('change', { bubbles: true }));
      } else {
        const content = preview.content || {};
        const html = type === 'footer' ? content.html : content.custom_html;
        if (typeof html === 'string') {
          const htmlSource = form.querySelector('[data-html-source]');
          const htmlField = form.querySelector('[name="footer_html"],[name="custom_html"],[data-menu-html]');
          if (htmlSource) { htmlSource.value = html; htmlSource.dispatchEvent(new Event('input', { bubbles: true })); }
          if (htmlField) { htmlField.value = html; htmlField.dispatchEvent(new Event('input', { bubbles: true })); }
        }
        if (type === 'menu' && content.metadata) {
          for (const key of ['name','slug']) {
            const field = form.querySelector('[name="' + key + '"]');
            if (field && typeof content.metadata[key] === 'string') field.value = content.metadata[key];
          }
        }
        if (type === 'footer' && typeof content.footer_menu_slug === 'string') {
          const field = form.querySelector('[name="footer_menu_slug"]');
          if (field) field.value = content.footer_menu_slug;
        }
      }
      paste.value = '';
      apply.disabled = true;
      status.textContent = 'پیش‌نمایش در ویرایشگر قرار گرفت؛ هنوز ذخیره نشده است. با رفرش صفحه، نسخه ذخیره‌شده قبلی برمی‌گردد.';
      status.dataset.state = 'success';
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
    status.textContent = paste.value.trim() ? 'کد آماده بررسی است.' : '';
    delete status.dataset.state;
  });
})();