(() => {
  'use strict';
  const panel = document.querySelector('[data-settings-panel="site_sync"]');
  if (!panel) return;
  const status = panel.querySelector('[data-site-sync-status]');
  const capabilitiesBox = panel.querySelector('[data-site-sync-capabilities]');
  const createForm = panel.querySelector('[data-site-sync-create-key]');
  const newKeyBox = panel.querySelector('[data-site-sync-new-key]');
  const newKeyValue = panel.querySelector('[data-site-sync-new-key-value]');
  const csrf = panel.querySelector('input[name="csrf"]')?.value || '';
  let busy = false;
  const setStatus = (message, error = false) => {
    status.textContent = message;
    status.classList.toggle('is-error', error);
  };
  const parseResponse = async response => {
    const raw = await response.text();
    let result;
    try { result = JSON.parse(raw.replace(/^\uFEFF/, '').trim()); }
    catch (_) { throw new Error('پاسخ سرور قابل پردازش نیست.'); }
    if (!response.ok || result?.ok !== true) throw new Error(result?.message || 'عملیات ناموفق بود.');
    return result;
  };
  const post = async formData => {
    const response = await fetch(window.location.href, {
      method: 'POST', body: formData, credentials: 'same-origin', cache: 'no-store',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    });
    return parseResponse(response);
  };
  createForm?.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy) return;
    busy = true;
    const button = createForm.querySelector('button[type="submit"]');
    button.disabled = true;
    newKeyBox.hidden = true;
    setStatus('در حال ساخت کلید API امن…');
    try {
      const result = await post(new FormData(createForm));
      const secret = result.key?.secret;
      if (typeof secret !== 'string' || !/^ssk_[A-Za-z0-9_-]{43}$/.test(secret)) throw new Error('کلید ساخته شد اما پاسخ آن معتبر نیست؛ فهرست کلیدها را بررسی کن.');
      newKeyValue.textContent = secret;
      newKeyBox.hidden = false;
      createForm.reset();
      setStatus('کلید ساخته شد. همین حالا آن را کپی و در نصب متصل‌کننده وارد کن.');
    } catch (error) {
      setStatus(error instanceof Error ? error.message : 'ساخت کلید API ناموفق بود.', true);
    } finally {
      button.disabled = false;
      busy = false;
    }
  });
  panel.querySelector('[data-site-sync-copy-new-key]')?.addEventListener('click', async () => {
    const secret = newKeyValue.textContent || '';
    if (!secret) return;
    try {
      await navigator.clipboard.writeText(secret);
      setStatus('کلید API کپی شد.');
    } catch (_) {
      const range = document.createRange();
      range.selectNodeContents(newKeyValue);
      const selection = window.getSelection();
      selection.removeAllRanges();
      selection.addRange(range);
      setStatus('کلید انتخاب شد؛ با Ctrl+C آن را کپی کن.');
    }
  });
  panel.querySelector('[data-site-sync-scan]')?.addEventListener('click', async event => {
    if (busy) return;
    busy = true;
    event.currentTarget.disabled = true;
    capabilitiesBox.hidden = true;
    setStatus('در حال بررسی اتصال امن و نسخه API سایت مقابل…');
    try {
      const data = new FormData();
      data.set('csrf', csrf);
      data.set('action', 'scan_site_sync_peer');
      const result = await post(data);
      const caps = result.capabilities || {};
      if (caps.apiVersion !== '1.0' || !Array.isArray(caps.collections)) throw new Error('نسخه یا قرارداد API سایت مقابل سازگار نیست.');
      capabilitiesBox.replaceChildren();
      const heading = document.createElement('strong');
      heading.textContent = 'API نسخه ' + caps.apiVersion + ' · سقف صفحه ' + String(caps.maxPageSize || '—');
      const list = document.createElement('ul');
      caps.collections.forEach(collection => {
        const item = document.createElement('li');
        const name = document.createElement('b');
        const labels = { content: 'برگه‌ها و مقالات', categories: 'دسته‌بندی‌ها', menus: 'منوها', site: 'تنظیمات عمومی', media: 'رسانه‌ها' };
        name.textContent = labels[collection.name] || collection.name;
        const mode = document.createElement('small');
        mode.textContent = collection.mode === 'bidirectional' ? 'دریافت و ارسال' : 'دریافت';
        item.append(name, mode);
        list.append(item);
      });
      capabilitiesBox.append(heading, list);
      capabilitiesBox.hidden = false;
      setStatus('اتصال امن برقرار شد. قرارداد API و مجموعه‌داده‌ها تأیید شدند.');
    } catch (error) {
      setStatus(error instanceof Error ? error.message : 'بررسی اتصال ناموفق بود.', true);
    } finally {
      event.currentTarget.disabled = false;
      busy = false;
    }
  });
})();