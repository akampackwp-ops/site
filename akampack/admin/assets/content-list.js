(() => {
  'use strict';

  const bulkForm = document.querySelector('[data-content-list-form]');
  const number = value => new Intl.NumberFormat('fa-IR').format(Number(value) || 0);
  const toLatin = value => String(value).replace(/[۰-۹]/g, digit => '۰۱۲۳۴۵۶۷۸۹'.indexOf(digit));

  const updateRow = (row, label, action) => {
    if (!row) return;
    const cell = row.querySelector('td:nth-child(3)');
    if (!cell) return;
    let button = cell.querySelector('button.content-status-action');
    if (button) button.remove();
    cell.classList.toggle('content-status-published', label === 'منتشرشده');
    cell.classList.toggle('content-status-draft', label === 'پیش‌نویس');
    cell.textContent = label + ' ';
    if (action === 'publish' || action === 'unpublish') {
      button = document.createElement('button');
      button.type = 'submit';
      button.className = 'content-status-action';
      button.dataset.saveIndicator = '';
      button.name = 'action';
      button.value = action;
      button.textContent = action === 'publish' ? 'انتشار' : 'لغو انتشار';
      button.setAttribute('form', row.dataset.statusForm || '');
      cell.append(button);
      window.cmsAdminSaveState?.(button, 'idle');
    }
  };

  const updateSummary = removed => {
    const summary = document.querySelector('.content-summary');
    if (!summary) return;
    const match = summary.textContent.match(/تعداد\s+([۰-۹0-9]+)/);
    const previous = match ? Number(toLatin(match[1])) : 0;
    const next = Math.max(0, previous - (Number(removed) || 0));
    summary.textContent = summary.textContent.replace(/تعداد\s+[۰-۹0-9]+/, 'تعداد ' + number(next) + ' مورد');
    const body = document.querySelector('.content-bulk-form tbody');
    if (body && visible === 0) {
      const row = document.createElement('tr');
      const cell = document.createElement('td');
      cell.colSpan = 5;
      cell.textContent = 'موردی در این فهرست باقی نمانده است.';
      row.append(cell);
      body.append(row);
    }
  };

  const send = async (form, button, onSuccess) => {
    if (!form || !button || form.dataset.pending === '1') return;
    form.dataset.pending = '1';
    button.disabled = true;
    window.cmsAdminSaveState?.(button, 'saving');
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 20000);
    try {
      const data = new FormData(form);
      if (button.name) data.set(button.name, button.value);
      const response = await fetch(form.action || window.location.href, {
        method: 'POST',
        body: data,
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        signal: controller.signal
      });
      let result;
      try { result = await response.json(); }
      catch (_) { throw new Error('پاسخ سرور قابل پردازش نیست.'); }
      if (!response.ok || !result || result.ok !== true) {
        throw new Error(typeof result?.message === 'string' ? result.message : 'عملیات انجام نشد.');
      }
      onSuccess(result);
      window.cmsAdminSaveState?.(button, 'success');
      window.setTimeout(() => {
        if (button.dataset.saveState === 'success') window.cmsAdminSaveState?.(button, 'idle');
      }, 3000);
    } catch (error) {
      const message = error?.name === 'AbortError' ? 'پاسخ سرور بیش از ۲۰ ثانیه طول کشید؛ وضعیت عملیات را با تازه‌سازی فهرست بررسی کن.' : (error instanceof Error ? error.message : 'ارتباط با سرور برقرار نشد.');
      window.cmsAdminSaveState?.(button, 'error', message);
    } finally {
      window.clearTimeout(timeout);
      button.disabled = false;
      delete form.dataset.pending;
    }
  };


  const appendDuplicateRow = (sourceRow, copy, form) => {
    if (!sourceRow || !copy || typeof copy.public_id !== 'string' || typeof copy.source_hash !== 'string') {
      throw new Error('اطلاعات برگه کپی‌شده کامل نیست؛ فهرست را تازه‌سازی کن.');
    }
    const row = sourceRow.cloneNode(true);
    const id = copy.public_id;
    const statusFormId = typeof copy.status_form_id === 'string' ? copy.status_form_id : '';
    row.dataset.statusForm = statusFormId;

    const checkbox = row.querySelector('[data-select-item]');
    if (checkbox) {
      checkbox.value = id;
      checkbox.checked = false;
      checkbox.setAttribute('aria-label', 'انتخاب ' + copy.title);
    }
    const hashInput = row.querySelector('input[name^="source_hash["]');
    if (hashInput) {
      hashInput.name = 'source_hash[' + id + ']';
      hashInput.value = copy.source_hash;
    }

    const titleLink = row.querySelector('.content-title-edit');
    if (titleLink) {
      titleLink.textContent = copy.title;
      titleLink.href = form.dataset.editBase + '?id=' + encodeURIComponent(id);
    }
    row.querySelectorAll('.content-duplicate-button,.content-delete-button').forEach(button => {
      button.disabled = false;
      button.removeAttribute('data-save-indicator');
      button.removeAttribute('data-save-state');
      button.classList.remove('is-saving', 'is-saved', 'has-save-error');
      button.querySelector(':scope > .save-indicator')?.remove();
      button.removeAttribute('aria-label');
      button.value = id;
      if (button.classList.contains('content-duplicate-button')) {
        button.setAttribute('aria-label', 'تکثیر ' + copy.title);
        button.title = 'تکثیر';
      } else {
        button.setAttribute('aria-label', 'حذف ' + copy.title);
      }
    });
    const statusCell = row.querySelector('td:nth-child(3)');
    if (statusCell) {
      statusCell.classList.remove('content-status-published');
      statusCell.classList.add('content-status-draft');
      statusCell.textContent = 'پیش‌نویس ';
      const isPage = form.querySelector('[name="content_type"]')?.value === 'page';
      for (const [action, label] of (isPage ? [] : [['publish', 'انتشار'], ['archive', 'بایگانی']])) {
        const actionButton = document.createElement('button');
        actionButton.type = 'submit';
        actionButton.className = 'content-status-action';
        actionButton.name = 'action';
        actionButton.value = action;
        actionButton.textContent = label;
        actionButton.setAttribute('form', statusFormId);
        statusCell.append(actionButton);
      }
    }
    const dateCell = row.querySelector('.content-date');
    if (dateCell) dateCell.textContent = copy.datetime || '';

    const statusForm = document.createElement('form');
    statusForm.id = statusFormId;
    statusForm.method = 'post';
    statusForm.action = form.dataset.statusAction;
    statusForm.hidden = true;
    statusForm.dataset.contentStatusForm = '';
    for (const [name, value] of [
      ['csrf', form.querySelector('[name="csrf"]')?.value || ''],
      ['public_id', id],
      ['content_type', form.querySelector('[name="content_type"]')?.value || 'page'],
      ['expected_hash', copy.source_hash]
    ]) {
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = name;
      input.value = value;
      statusForm.append(input);
    }
    document.body.append(statusForm);
    sourceRow.after(row);

    const summary = document.querySelector('.content-summary-total strong');
    if (summary) {
      const count = Number(toLatin(summary.textContent.trim())) || 0;
      summary.textContent = number(count + 1);
    }
    return row;
  };

  document.addEventListener('submit', event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    const button = event.submitter instanceof HTMLButtonElement ? event.submitter : null;

    if (form === bulkForm) {
      if (!button) return;
      const isSingleDelete = button.name === 'delete_one';
      const isDuplicate = button.name === 'duplicate_one';
      if (isDuplicate) {
        event.preventDefault();
        const sourceRow = button.closest('tr');
        const title = sourceRow?.querySelector('.content-title-edit')?.textContent?.trim() || 'این مورد';
        if (!sourceRow) return;
        button.dataset.saveIndicator = '';
        send(form, button, result => {
          const copy = Array.isArray(result.copies) ? result.copies[0] : null;
          appendDuplicateRow(sourceRow, copy, form);
          window.cmsAdminSaveState?.(button, 'success');
        });
        return;
      }
      if (isSingleDelete) {
        const title = button.closest('tr')?.querySelector('.content-title-edit')?.textContent?.trim() || 'این مورد';
        if (!window.confirm('«' + title + '» برای همیشه حذف شود؟')) {
          event.preventDefault();
          return;
        }
      } else {
        const selected = Array.from(form.querySelectorAll('[data-select-item]:checked'));
        const action = form.querySelector('[name="bulk_action"]')?.value || '';
        if (!action) { event.preventDefault(); window.alert('ابتدا عملیات گروهی را انتخاب کن.'); return; }
        if (!selected.length) { event.preventDefault(); window.alert('ابتدا حداقل یک مورد را انتخاب کن.'); return; }
        const messages = {
          delete: 'آیا از حذف دائمی ' + selected.length + ' مورد انتخاب‌شده مطمئنی؟',
          publish: 'انتشار ' + selected.length + ' پیش‌نویس انتخاب‌شده انجام شود؟',
          archive: 'بایگانی ' + selected.length + ' پیش‌نویس انتخاب‌شده انجام شود؟',
          restore: 'بازگرداندن ' + selected.length + ' مورد انتخاب‌شده به پیش‌نویس انجام شود؟'
        };
        if (!window.confirm(messages[action] || 'عملیات روی موارد انتخاب‌شده انجام شود؟')) {
          event.preventDefault();
          return;
        }
      }

      const action = isSingleDelete ? 'delete' : (form.querySelector('[name="bulk_action"]')?.value || '');
      // Only bulk publishing belongs to the asynchronous publish workflow.
      // Delete, archive and restore retain their native POST/redirect behavior.
      if (isSingleDelete || action !== 'publish') return;

      event.preventDefault();
      button.setAttribute('data-save-indicator', '');
      const ids = Array.from(form.querySelectorAll('[data-select-item]:checked')).map(item => item.value);
      send(form, button, result => {
        (result.ids || ids).forEach(id => {
          const checkbox = Array.from(form.querySelectorAll('[data-select-item]')).find(item => item.value === id);
          const row = checkbox?.closest('tr');
          if (action === 'delete') {
            row?.remove();
            return;
          }
          const labels = { publish: 'منتشرشده', archive: 'بایگانی', restore: 'پیش‌نویس' };
          if (labels[action]) updateRow(row, labels[action], action === 'publish' ? 'unpublish' : action === 'restore' ? 'publish' : null);
        });
        if (action === 'delete') updateSummary(result.completed || ids.length);
        const selectAll = form.querySelector('[data-select-all]');
        if (selectAll) { selectAll.checked = false; selectAll.indeterminate = false; }
        form.querySelectorAll('[data-select-item]').forEach(item => { item.checked = false; });
      });
      return;
    }

    if (form.matches('[data-content-status-form]')) {
      if (!button) return;
      const action = button.value || '';
      const message = action === 'publish' ? 'این محتوا منتشر شود؟' : action === 'unpublish' ? 'انتشار این محتوا لغو شود؟' : '';
      if (message && !window.confirm(message)) { event.preventDefault(); return; }
      event.preventDefault();
      send(form, button, result => {
        const id = result.id || form.querySelector('[name="public_id"]')?.value || '';
        const checkbox = Array.from(document.querySelectorAll('[data-select-item]')).find(item => item.value === id);
        const row = checkbox?.closest('tr');
        updateRow(row, result.status === 'published' ? 'منتشرشده' : 'پیش‌نویس', result.status === 'published' ? 'unpublish' : 'publish');
      });
    }
  });

  const selectAll = bulkForm?.querySelector('[data-select-all]');
  const items = () => Array.from(bulkForm?.querySelectorAll('[data-select-item]') || []);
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
})();
