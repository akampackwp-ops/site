(() => {
  'use strict';

  const form = document.querySelector('body:is(.page-editor,.article-editor) main form');
  const button = form?.querySelector('[data-content-export]');
  const importTool = form?.querySelector('[data-content-import]');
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

  const showError = (message, heading = 'دریافت خروجی انجام نشد') => {
    title.textContent = heading;
    report.value = message || 'گزارش خطا خالی است.';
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


  // Stage 16: local-only preflight. The File object remains in memory for the
  // later import stage; its bytes are not uploaded or persisted here.
  let selectedImportFile = null;
  const importInput = importTool?.querySelector('[data-content-import-file]');
  const importName = importTool?.querySelector('[data-content-import-name]');
  const importStatus = importTool?.querySelector('[data-content-import-status]');

  const isRecord = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
  const exactKeys = (value, expected) => isRecord(value)
    && Object.keys(value).length === expected.length
    && expected.every((key) => Object.prototype.hasOwnProperty.call(value, key));

  const inspectImportFile = async (file) => {
    const issues = [];
    const issue = (path, message, action) => issues.push(
      'مسیر فایل: ' + path + '\\nشرح: ' + message + '\\nاقدام پیشنهادی: ' + action
    );

    if (!(file instanceof File)) {
      issue('
  updateAvailability();
})();
, 'فایل انتخاب‌شده قابل خواندن نیست.', 'یک فایل JSON معتبر انتخاب کنید.');
    } else {
      if (file.size === 0) issue('
  updateAvailability();
})();
, 'فایل خالی است.', 'فایل خروجی کامل را انتخاب کنید.');
      if (file.size > 5242880) issue('
  updateAvailability();
})();
, 'حجم فایل از سقف ۵ مگابایت بیشتر است.', 'فایل خروجی را دوباره با اندازه مجاز دریافت کنید.');
      if (!/\\.json$/i.test(file.name)) issue('
  updateAvailability();
})();
, 'پسوند فایل JSON نیست.', 'فایل با پسوند .json انتخاب کنید.');
    }
    if (issues.length) return { ok: false, report: issues.join('\\n\\n') };

    let parsed;
    try {
      const raw = await file.text();
      parsed = JSON.parse(raw);
    } catch (_) {
      issue('
  updateAvailability();
})();
, 'محتوای فایل JSON معتبر نیست یا با کدگذاری UTF-8 خوانده نشد.', 'فایل را از خروجی اصلی دوباره دریافت کنید.');
      return { ok: false, report: issues.join('\\n\\n') };
    }

    if (!exactKeys(parsed, ['format', 'format_version', 'content_type', 'exported_at', 'content'])) {
      issue('
  updateAvailability();
})();
, 'ساختار اصلی فایل با قالب انتقال نسخه اول مطابقت ندارد.', 'از فایل خروجی Kaveh با قالب نسخه اول استفاده کنید.');
      return { ok: false, report: issues.join('\\n\\n') };
    }
    if (parsed.format !== 'kaveh-content-transfer') issue('format', 'شناسه قالب انتقال شناخته‌شده نیست.', 'فایل خروجی معتبر Kaveh را انتخاب کنید.');
    if (parsed.format_version !== 1) issue('format_version', 'نسخه فایل انتقال پشتیبانی نمی‌شود.', 'فایل نسخه اول را انتخاب کنید.');
    if (parsed.content_type !== typeField.value) issue('content_type', 'نوع محتوای فایل با ویرایشگر فعلی یکسان نیست.', 'فایل برگه را در ویرایشگر برگه و فایل مقاله را در ویرایشگر مقاله انتخاب کنید.');
    if (typeof parsed.exported_at !== 'string' || !/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d+)?(?:Z|[+-]\\d{2}:\\d{2})$/.test(parsed.exported_at)) {
      issue('exported_at', 'زمان تولید فایل قالب معتبر ISO 8601 ندارد.', 'فایل خروجی اصلی را دوباره دریافت کنید.');
    }

    const expectedContentKeys = typeField.value === 'article'
      ? ['metadata', 'document', 'html', 'categories']
      : ['metadata', 'document', 'html'];
    if (!exactKeys(parsed.content, expectedContentKeys)) {
      issue('content', 'ساختار محتوای فایل ناقص است یا کلید ناشناخته دارد.', 'فایل را با قالب انتقال نسخه اول دوباره دریافت کنید.');
    } else {
      if (!isRecord(parsed.content.metadata)) issue('content.metadata', 'بخش اطلاعات محتوا یک شیء معتبر نیست.', 'فایل خروجی اصلی را دوباره دریافت کنید.');
      else {
        if (typeof parsed.content.metadata.title !== 'string') issue('content.metadata.title', 'عنوان محتوا وجود ندارد یا معتبر نیست.', 'اطلاعات فایل خروجی را بررسی کنید.');
        if (typeof parsed.content.metadata.slug !== 'string') issue('content.metadata.slug', 'نشانی محتوا وجود ندارد یا معتبر نیست.', 'اطلاعات فایل خروجی را بررسی کنید.');
      }
      if (!isRecord(parsed.content.document)) issue('content.document', 'سند محتوایی یک شیء معتبر نیست.', 'فایل خروجی اصلی را دوباره دریافت کنید.');
      if (typeof parsed.content.html !== 'string') issue('content.html', 'نسخه HTML محتوا وجود ندارد یا معتبر نیست.', 'فایل خروجی اصلی را دوباره دریافت کنید.');
      if (typeField.value === 'article' && !Array.isArray(parsed.content.categories)) issue('content.categories', 'فهرست دسته‌بندی مقاله معتبر نیست.', 'فایل خروجی مقاله را دوباره دریافت کنید.');
    }

    return { ok: issues.length === 0, report: issues.join('\\n\\n') };
  };

  if (importInput && importName && importStatus) {
    importInput.addEventListener('change', async () => {
      const file = importInput.files?.[0] || null;
      selectedImportFile = null;
      importName.textContent = file ? file.name : 'فایلی انتخاب نشده است.';
      importStatus.textContent = file ? 'در حال بررسی ساختار اولیه فایل…' : 'منتظر انتخاب فایل';
      if (!file) return;

      importInput.disabled = true;
      try {
        const result = await inspectImportFile(file);
        if (!result.ok) {
          importStatus.textContent = 'ساختار اولیه فایل معتبر نیست.';
          importStatus.dataset.state = 'error';
          showError('بررسی اولیه فایل ناموفق بود.\\n\\n' + result.report, 'بررسی فایل درون‌ریزی ناموفق بود');
          importInput.value = '';
          importName.textContent = 'فایل رد شد؛ فایل دیگری انتخاب کنید.';
          return;
        }
        selectedImportFile = file;
        importStatus.textContent = 'ساختار اولیه معتبر است؛ هنوز هیچ تغییری در محتوا اعمال نشده است.';
        importStatus.dataset.state = 'success';
        title.textContent = 'بررسی اولیه فایل موفق بود';
        report.value = 'قالب، نسخه، نوع محتوا و ساختار اصلی فایل بررسی شد.\\nاین بررسی جایگزین اعتبارسنجی کامل سمت سرور نیست. در این مرحله هیچ داده‌ای ارسال یا ذخیره نشده و محتوای فعلی بدون تغییر است.';
      } catch (_) {
        selectedImportFile = null;
        importStatus.textContent = 'خواندن فایل با خطا روبه‌رو شد.';
        importStatus.dataset.state = 'error';
        showError('مرورگر نتوانست فایل را بخواند. فایل دیگری انتخاب کنید.', 'بررسی فایل درون‌ریزی ناموفق بود');
      } finally {
        importInput.disabled = false;
      }
    });
  }

  document.addEventListener('cms:content-saved', updateAvailability);
  updateAvailability();
})();
