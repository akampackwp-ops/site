(() => {
  'use strict';
  const panel = document.querySelector('[data-settings-panel="site_sync"]');
  if (!panel) return;
  const status = panel.querySelector('[data-site-sync-status]');
  const review = panel.querySelector('[data-site-sync-review]');
  const list = panel.querySelector('[data-site-sync-change-list]');
  const summary = panel.querySelector('[data-site-sync-summary]');
  const csrf = panel.querySelector('input[name="csrf"]')?.value || '';
  let stageId = '';
  let changes = [];
  let busy = false;
  const setStatus = (message, error = false) => {
    status.textContent = message;
    status.classList.toggle('is-error', error);
  };
  const request = async (action, selection = []) => {
    const data = new FormData();
    data.set('csrf', csrf);
    data.set('action', action);
    if (stageId) data.set('stage_id', stageId);
    if (selection.length) data.set('selection', JSON.stringify(selection));
    const response = await fetch(window.location.href, {
      method: 'POST', body: data, credentials: 'same-origin', cache: 'no-store',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    });
    const text = await response.text();
    let result;
    try { result = JSON.parse(text.replace(/^\uFEFF/, '').trim()); }
    catch (_) { throw new Error('پاسخ سرور قابل پردازش نیست.'); }
    if (!response.ok || result?.ok !== true) throw new Error(result?.message || 'عملیات همگام‌سازی ناموفق بود.');
    return result;
  };
  const typeNames = { content: 'محتوا', categories: 'دسته‌بندی', menus: 'منو', media: 'رسانه', site: 'تنظیمات سایت' };
  const stateNames = {
    'only-local': 'فقط در این سایت',
    'only-remote': 'فقط در سایت مقابل',
    different: 'نسخه‌ها متفاوت‌اند',
    'delete-conflict': 'تعارض حذف و ویرایش'
  };
  const renderChanges = rows => {
    changes = Array.isArray(rows) ? rows : [];
    list.replaceChildren();
    summary.textContent = new Intl.NumberFormat('fa-IR').format(changes.length) + ' مورد نیازمند بررسی';
    changes.forEach((item, index) => {
      const row = document.createElement('label');
      row.className = 'site-sync-change';
      row.dataset.state = item.state;
      row.dataset.collection = item.collection;
      const check = document.createElement('input');
      check.type = 'checkbox';
      check.value = String(index);
      check.dataset.index = String(index);
      check.checked = false;
      const main = document.createElement('span');
      main.className = 'site-sync-change-main';
      const name = document.createElement('strong');
      name.textContent = String(item.label || item.id);
      const meta = document.createElement('small');
      meta.textContent = (typeNames[item.collection] || item.collection) + ' · ' + (stateNames[item.state] || item.state);
      const details = document.createElement('small');
      const localState = item.local?.state === 'active' ? 'موجود در این سایت' : item.local?.state === 'deleted' ? 'حذف‌شده در این سایت' : 'در این سایت موجود نیست';
      const remoteState = item.remote?.state === 'active' ? 'موجود در سایت مقابل' : item.remote?.state === 'deleted' ? 'حذف‌شده در سایت مقابل' : 'در سایت مقابل موجود نیست';
      details.textContent = localState + ' · ' + remoteState;
      main.append(name, meta, details);
      if (item.state === 'delete-conflict') check.disabled = true;
      row.append(check, main);
      list.append(row);
    });
    review.hidden = false;
  };
  const scan = async () => {
    if (busy) return;
    busy = true;
    review.hidden = true;
    setStatus('در حال دریافت تغییرات صفحه‌بندی‌شده و مقایسه نسخه‌ها…');
    try {
      const result = await request('scan_site_sync_peer');
      stageId = String(result.stage_id || '');
      renderChanges(result.changes);
      setStatus('مقایسه کامل شد. برای هر جهت، موارد موردنظر را انتخاب کن.');
    } catch (error) {
      setStatus(error instanceof Error ? error.message : 'بررسی سایت مقابل ناموفق بود.', true);
    } finally { busy = false; }
  };
  const transfer = async direction => {
    if (busy) return;
    const selectedIndexes = Array.from(list.querySelectorAll('input[type="checkbox"]:checked'))
      .map(box => Number(box.dataset.index)).filter(Number.isInteger);
    const selected = selectedIndexes.map(index => changes[index]).filter(Boolean);
    const allowed = selected.filter(item => direction === 'send'
      ? item.local?.state === 'active' && item.state !== 'delete-conflict'
      : item.remote?.state === 'active' && item.state !== 'delete-conflict');
    if (!allowed.length) {
      setStatus(direction === 'send' ? 'مورد فعالی برای ارسال انتخاب نشده است.' : 'مورد فعالی برای دریافت انتخاب نشده است.', true);
      return;
    }
    if (allowed.length > 25) { setStatus('در هر مرحله حداکثر ۲۵ رکورد را انتخاب کن.', true); return; }
    if (allowed.some(item => item.collection === 'media') && allowed.length > 1) {
      setStatus('برای حفظ یکپارچگی، فایل رسانه را جداگانه و هر بار فقط یک مورد همگام‌سازی کن.', true);
      return;
    }
    const payload = allowed.map(item => ({
      collection: item.collection,
      id: item.id,
      localRevision: item.local?.revision ?? null,
      remoteRevision: item.remote?.revision ?? null
    }));
    const label = direction === 'send' ? 'ارسال به سایت مقابل' : 'دریافت از سایت مقابل';
    if (!window.confirm(label + ' برای ' + allowed.length + ' رکورد انتخاب‌شده انجام شود؟')) return;
    busy = true;
    setStatus('در حال ' + label + '؛ نسخه مقصد پیش از اعمال دوباره بررسی می‌شود…');
    try {
      const result = await request(direction === 'send' ? 'send_site_sync_changes' : 'receive_site_sync_changes', payload);
      setStatus(label + ' انجام شد؛ ' + new Intl.NumberFormat('fa-IR').format(result.result?.applied || allowed.length) + ' رکورد اعمال شد.');
      busy = false;
      await scan();
    } catch (error) {
      setStatus(error instanceof Error ? error.message : 'انتقال اطلاعات ناموفق بود.', true);
    } finally { busy = false; }
  };
  panel.querySelector('[data-site-sync-scan]')?.addEventListener('click', scan);
  panel.querySelector('[data-site-sync-test]')?.addEventListener('click', async () => {
    if (busy) return;
    busy = true;
    setStatus('در حال آزمایش کلید و نسخه API سایت مقابل…');
    try {
      const result = await request('test_site_sync_peer');
      setStatus('اتصال تأیید شد؛ API نسخه ' + String(result.capabilities?.apiVersion || 'نامشخص') + ' در دسترس است.');
    } catch (error) {
      setStatus(error instanceof Error ? error.message : 'آزمایش اتصال ناموفق بود.', true);
    } finally { busy = false; }
  });
  panel.querySelector('[data-site-sync-send]')?.addEventListener('click', () => transfer('send'));
  panel.querySelector('[data-site-sync-receive]')?.addEventListener('click', () => transfer('receive'));
  panel.querySelector('[data-copy-issued-key]')?.addEventListener('click', async () => {
    const key = panel.querySelector('[data-site-sync-issued-key]')?.value || '';
    if (!key) return;
    try { await navigator.clipboard.writeText(key); setStatus('کلید API کپی شد؛ آن را در نصب مقابل ثبت کن.'); }
    catch (_) { const field = panel.querySelector('[data-site-sync-issued-key]'); field?.focus(); field?.select(); setStatus('کلید انتخاب شد؛ با Ctrl+C آن را کپی کن.'); }
  });
})();