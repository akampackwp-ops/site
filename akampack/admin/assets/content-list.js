(() => {
  const form = document.querySelector('[data-content-list-form]');
  if (!form) return;
  const selectAll = form.querySelector('[data-select-all]');
  const items = () => Array.from(form.querySelectorAll('[data-select-item]'));
  const updateSelectAll = () => {
    if (!selectAll) return;
    const boxes = items();
    const checked = boxes.filter(box => box.checked).length;
    selectAll.checked = boxes.length > 0 && checked === boxes.length;
    selectAll.indeterminate = checked > 0 && checked < boxes.length;
  };
  selectAll?.addEventListener('change', () => {
    items().forEach(box => { box.checked = selectAll.checked; });
    updateSelectAll();
  });
  items().forEach(box => box.addEventListener('change', updateSelectAll));
  form.addEventListener('submit', event => {
    const submitter = event.submitter;
    if (submitter?.name === 'delete_one') {
      const row = submitter.closest('tr');
      const title = row?.querySelector('.content-title-edit')?.textContent?.trim() || 'این مورد';
      if (!window.confirm('«' + title + '» برای همیشه حذف شود؟')) event.preventDefault();
      return;
    }
    const selected = items().filter(box => box.checked);
    const action = form.querySelector('[name="bulk_action"]')?.value || '';
    if (!action) { event.preventDefault(); window.alert('ابتدا عملیات گروهی را انتخاب کن.'); return; }
    if (selected.length === 0) { event.preventDefault(); window.alert('ابتدا حداقل یک مورد را انتخاب کن.'); return; }
    const messages = {
      delete: 'آیا از حذف دائمی ' + selected.length + ' مورد انتخاب‌شده مطمئنی؟',
      publish: 'انتشار ' + selected.length + ' پیش‌نویس انتخاب‌شده انجام شود؟',
      archive: 'بایگانی ' + selected.length + ' پیش‌نویس انتخاب‌شده انجام شود؟',
      restore: 'بازگرداندن ' + selected.length + ' مورد انتخاب‌شده به پیش‌نویس انجام شود؟'
    };
    if (!window.confirm(messages[action] || 'عملیات روی موارد انتخاب‌شده انجام شود؟')) event.preventDefault();
  });
  document.addEventListener('submit', async event => {
    const statusForm = event.target;
    if (!(statusForm instanceof HTMLFormElement) || !statusForm.matches('[data-content-status-form]')) return;
    const action = event.submitter?.value || '';
    const message = action === 'publish'
      ? 'این محتوا منتشر شود؟'
      : action === 'unpublish' ? 'انتشار این محتوا لغو شود؟' : '';
    if (message && !window.confirm(message)) { event.preventDefault(); return; }
    event.preventDefault();
    const button = event.submitter;
    window.cmsAdminSaveState?.(button, 'saving');
    try {
      const data = new FormData(statusForm);
      if (button?.name) data.set(button.name, button.value);
      const response = await fetch(statusForm.action, { method: 'POST', body: data, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
      const result = await response.json();
      if (!response.ok || result.ok !== true) throw new Error(result.message || 'تغییر وضعیت انجام نشد.');
      const row = document.querySelector('button[form="' + statusForm.id + '"]')?.closest('tr');
      row?.remove();
      window.cmsAdminSaveState?.(button, 'success');
    } catch (error) {
      window.cmsAdminSaveState?.(button, 'error', error.message);
    }
  });
  updateSelectAll();
})();
