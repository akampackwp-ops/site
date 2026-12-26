(() => {
  'use strict';

  const form = document.querySelector('body:is(.page-editor,.article-editor) main form');
  if (!form) return;

  const saveButtons = Array.from(form.querySelectorAll('button[type="submit"][data-save-indicator]'));
  const idField = form.querySelector('input[name="public_id"]');
  const hashField = form.querySelector('input[name="expected_hash"]');
  if (!saveButtons.length || !idField || !hashField) return;

  let saving = false;

  const setState = (button, state, message = '') => {
    if (typeof window.cmsAdminSaveState === 'function') {
      window.cmsAdminSaveState(button, state);
    } else {
      button.dataset.saveState = state;
    }
    if (message) button.title = message;
    else button.removeAttribute('title');
  };

  const setButtonsDisabled = (disabled) => {
    saveButtons.forEach((button) => {
      if (disabled) {
        button.dataset.wasDisabled = button.disabled ? '1' : '0';
        button.disabled = true;
      } else {
        button.disabled = button.dataset.wasDisabled === '1';
        delete button.dataset.wasDisabled;
      }
    });
  };

  form.addEventListener('submit', async (event) => {
    if (saving) {
      event.preventDefault();
      return;
    }

    const activeButton = document.activeElement instanceof HTMLButtonElement
      ? document.activeElement
      : null;
    const submitter = event.submitter instanceof HTMLButtonElement && saveButtons.includes(event.submitter)
      ? event.submitter
      : (activeButton && saveButtons.includes(activeButton) ? activeButton : saveButtons[0]);
    if (!submitter || !saveButtons.includes(submitter)) return;

    event.preventDefault();
    saving = true;
    setButtonsDisabled(true);
    setState(submitter, 'saving');

    try {
      const body = new FormData(form);
      const builderRevision = form.dataset.builderRevision || '';
      if (submitter.name) body.set(submitter.name, submitter.value);

      const response = await fetch(form.action || window.location.href, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body
      });

      let result;
      try {
        result = await response.json();
      } catch (_) {
        throw new Error('پاسخ سرور قابل پردازش نیست.');
      }

      if (!response.ok || !result || result.ok !== true) {
        const message = result && typeof result.message === 'string'
          ? result.message
          : 'ذخیره محتوا انجام نشد.';
        throw new Error(message);
      }

      if (typeof result.public_id !== 'string' || !result.public_id
        || typeof result.source_hash !== 'string'
        || !/^[a-f0-9]{64}$/.test(result.source_hash)
        || !['draft', 'published'].includes(result.status)) {
        throw new Error('اطلاعات نسخه ذخیره‌شده معتبر نیست؛ وضعیت ذخیره را بررسی کنید.');
      }

      idField.value = result.public_id;
      hashField.value = result.source_hash;
      document.dispatchEvent(new CustomEvent('cms:content-saved', { detail: { publicId: result.public_id, status: result.status, builderRevision, sourceJson: body.get('source_json') } }));

      const publishButton = form.querySelector('button[name="target_status"][value="published"]');
      if (publishButton && publishButton.firstChild) {
        publishButton.firstChild.nodeValue = result.status === 'published' ? 'بروزرسانی' : 'انتشار';
      }
      form.dataset.contentStatus = result.status;
      if (form.closest('body.article-editor') && result.status === 'draft') {
        const publicationDate = form.querySelector('input[name="published_at"]');
        if (publicationDate) publicationDate.value = '';
      }

      const currentUrl = new URL(window.location.href);
      currentUrl.searchParams.set('id', result.public_id);
      window.history.replaceState({}, '', currentUrl.pathname + currentUrl.search + currentUrl.hash);

      saveButtons.forEach((button) => {
        if (button !== submitter) setState(button, 'idle');
      });
      setState(submitter, 'success');
      window.setTimeout(() => {
        if (submitter.dataset.saveState === 'success') setState(submitter, 'idle');
      }, 3200);
    } catch (error) {
      const message = error instanceof Error ? error.message : 'ارتباط با سرور برقرار نشد.';
      setState(submitter, 'error', message);
    } finally {
      setButtonsDisabled(false);
      saving = false;
    }
  });

  form.addEventListener('input', (event) => {
    if (event.target instanceof HTMLElement && event.target.closest('button')) return;
    saveButtons.forEach((button) => {
      if (button.dataset.saveState === 'success' || button.dataset.saveState === 'error') {
        setState(button, 'idle');
      }
    });
  });
})();