(() => {
  'use strict';
  const panel = document.querySelector('[data-settings-panel="site_sync"]');
  if (!panel) return;
  const status = panel.querySelector('[data-site-sync-status]');
  const review = panel.querySelector('[data-site-sync-review]');
  const list = panel.querySelector('[data-site-sync-change-list]');
  const summary = panel.querySelector('[data-site-sync-summary]');
  const overwrite = panel.querySelector('[data-site-sync-overwrite]');
  const csrf = panel.querySelector('input[name="csrf"]')?.value || '';
  let stageId = '';
  let busy = false;
  const setStatus = (message, error = false) => {
    status.textContent = message;
    status.classList.toggle('is-error', error);
  };
  const request = async (action, selected = []) => {
    const data = new FormData();
    data.set('csrf', csrf);
    data.set('action', action);
    if (stageId) data.set('stage_id', stageId);
    if (overwrite.checked) data.set('allow_overwrite', 'yes');
    selected.forEach(key => data.append('selection[]', key));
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
  const renderChanges = rows => {
    const changes = Array.isArray(rows) ? rows : [];
    list.replaceChildren();
    summary.textContent = changes.length
      ? new Intl.NumberFormat('fa-IR').format(changes.length) + ' تغییر یا تفاوت پیدا شد'
      : 'دو سایت در موارد قابل همگام‌سازی یکسان هستند.';
    changes.forEach(item => {
      const row = document.createElement('label');
      row.className = 'site-sync-change';
      row.dataset.side = item.side;
      row.dataset.state = item.state;
      const check = document.createElement('input');
      check.type = 'checkbox';
      check.value = String(item.type) + ':' + String(item.key);
      check.dataset.side = String(item.side);
      check.dataset.state = String(item.state);
      check.checked = false;
      const main = document.createElement('span');
      main.className = 'site-sync-change-main';
      const name = document.createElement('strong');
      name.textContent = String(item.label || item.key);
      const meta = document.createElement('small');
      const typeNames = { content: 'محتوا', categories: 'دسته‌بندی', menus: 'منو', media: 'رسانه', site: 'تنظیمات سایت' };
      const sideName = item.side === 'local' ? 'ارسال از این سایت' : 'دریافت از سایت مقابل';
      const stateName = item.state === 'different' ? 'محتوای متفاوت' : 'فقط در ' + (item.side === 'local' ? 'این سایت' : 'سایت مقابل');
      meta.textContent = (typeNames[item.type] || item.type) + ' · ' + sideName + ' · ' + stateName;
      main.append(name, meta);
      row.append(check, main);
      list.append(row);
    });
    review.hidden = false;
  };
  const scan = async () => {
    if (busy) return;
    busy = true;
    review.hidden = true;
    setStatus('در حال اتصال و مقایسه اطلاعات دو سایت…');
    try {
      const result = await request('scan_site_sync_peer');
      stageId = String(result.stage_id || '');
      renderChanges(result.changes);
      setStatus('بررسی کامل شد. موارد موردنیاز را انتخاب کن.');
    } catch (error) {
      setStatus(error instanceof Error ? error.message : 'بررسی سایت مقابل ناموفق بود.', true);
    } finally { busy = false; }
  };
  const transfer = async direction => {
    if (busy) return;
    const side = direction === 'send' ? 'local' : 'remote';
    const boxes = Array.from(list.querySelectorAll('input[type="checkbox"]:checked')).filter(box => box.dataset.side === side);
    const selected = [...new Set(boxes.map(box => box.value))];
    if (!selected.length) { setStatus('برای این عملیات موردی انتخاب نشده است.', true); return; }
    if (boxes.some(box => box.dataset.state === 'different') && !overwrite.checked) {
      setStatus('برای جایگزینی موارد متفاوت، ابتدا تأیید جایگزینی را فعال کن.', true); return;
    }
    const label = direction === 'send' ? 'ارسال' : 'دریافت';
    if (!window.confirm(label + ' ' + selected.length + ' مورد انتخاب‌شده انجام شود؟')) return;
    busy = true;
    setStatus('در حال ' + label + ' اطلاعات انتخاب‌شده…');
    try {
      const result = await request(direction === 'send' ? 'send_site_sync_changes' : 'receive_site_sync_changes', selected);
      const counts = result.result?.counts || {};
      const total = Object.values(counts).reduce((sum, value) => sum + (Number(value) || 0), 0);
      setStatus(label + ' انجام شد؛ ' + new Intl.NumberFormat('fa-IR').format(total) + ' مورد پردازش شد.');
      busy = false;
      await scan();
    } catch (error) {
      setStatus(error instanceof Error ? error.message : 'انتقال اطلاعات ناموفق بود.', true);
    } finally { busy = false; }
  };
  panel.querySelector('[data-site-sync-scan]')?.addEventListener('click', scan);
  panel.querySelector('[data-site-sync-send]')?.addEventListener('click', () => transfer('send'));
  panel.querySelector('[data-site-sync-receive]')?.addEventListener('click', () => transfer('receive'));
  const secret = panel.querySelector('input[name="shared_secret"]');
  panel.querySelector('[data-generate-sync-key]')?.addEventListener('click', () => {
    if (!window.crypto?.getRandomValues) { setStatus('ساخت کلید امن در این مرورگر پشتیبانی نمی‌شود.', true); return; }
    const bytes = new Uint8Array(32); window.crypto.getRandomValues(bytes);
    secret.value = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
    secret.dispatchEvent(new Event('input', { bubbles: true }));
    setStatus('کلید جدید ساخته شد؛ آن را در هر دو نصب یکسان ثبت کن.');
  });
  panel.querySelector('[data-copy-sync-key]')?.addEventListener('click', async () => {
    if (!secret.value) { setStatus('ابتدا کلید را بساز یا وارد کن.', true); return; }
    try { await navigator.clipboard.writeText(secret.value); setStatus('کلید در کلیپ‌بورد کپی شد.'); }
    catch (_) { secret.focus(); secret.select(); setStatus('کلید انتخاب شد؛ با Ctrl+C آن را کپی کن.'); }
  });
})();