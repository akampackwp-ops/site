(() => {
  'use strict';
  const status = document.querySelector('[data-github-ajax-status]');
  const setStatus = (message, failed = false) => {
    if (!status) return;
    status.textContent = message || '';
    status.classList.toggle('error', failed);
    status.hidden = !message;
  };
  const copyGithubPrompt = async (button) => {
    const prompt = button.getAttribute('data-chatgpt-prompt') || '';
    const feedback = button.parentElement.querySelector('[data-copy-feedback]');
    const iconMarkup = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="8" y="8" width="13" height="13" rx="2"/><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h3"/></svg>';
    const showCopyMessage = (message, failed = false) => {
      button.textContent = message;
      button.classList.toggle('is-done', !failed);
      button.classList.toggle('is-error', failed);
      if (feedback) {
        feedback.textContent = message;
        feedback.hidden = false;
        feedback.classList.add('is-visible');
        feedback.classList.toggle('is-error', failed);
      }
    };
    const resetCopyMessage = () => {
      button.classList.remove('is-done', 'is-error');
      button.innerHTML = iconMarkup;
      if (feedback) {
        feedback.hidden = true;
        feedback.classList.remove('is-visible', 'is-error');
      }
    };
    if (!prompt.trim()) {
      showCopyMessage('متن خالی است', true);
      window.setTimeout(resetCopyMessage, 2600);
      return;
    }
    try {
      if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        await navigator.clipboard.writeText(prompt);
      } else {
        const helper = document.createElement('textarea');
        helper.value = prompt;
        helper.setAttribute('readonly', '');
        helper.style.position = 'fixed';
        helper.style.top = '0';
        helper.style.left = '-9999px';
        document.body.appendChild(helper);
        helper.select();
        const copied = document.execCommand('copy');
        helper.remove();
        if (!copied) throw new Error('کپی انجام نشد');
      }
      showCopyMessage('✓ کپی شد');
      window.setTimeout(resetCopyMessage, 2200);
    } catch (error) {
      showCopyMessage('کپی نشد', true);
      window.setTimeout(resetCopyMessage, 2600);
    }
  };
  document.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('.github-chatgpt-prompt') : null;
    if (!button) return;
    event.preventDefault();
    copyGithubPrompt(button);
  }, true);

  const refreshCard = async () => {
    const page = await fetch(window.location.pathname + window.location.search, { credentials: 'same-origin', cache: 'no-store' });
    if (!page.ok) return;
    const markup = await page.text();
    const parsed = new DOMParser().parseFromString(markup, 'text/html');
    const currentCard = document.querySelector('.github-card-wide');
    const nextCard = parsed.querySelector('.github-card-wide');
    if (currentCard && nextCard) currentCard.replaceWith(nextCard);
  };
  document.addEventListener('submit', async (event) => {
    const form = event.target instanceof Element ? event.target.closest('form.github-action-publish, form.github-action-refresh') : null;
    if (!form) return;
      event.preventDefault();
      event.stopImmediatePropagation();
    if (form.dataset.busy === '1') return;
    form.dataset.busy = '1';
    const publishing = form.classList.contains('github-action-publish');
    const button = form.querySelector('button[type="submit"]');
    if (button) button.disabled = true;
    let sent = 0;
    let failed = 0;
    let keepGoing = true;
    let prepareSharedIndexes = true;
    try {
      while (keepGoing) {
        const payload = new FormData(form);
        if (publishing) {
          payload.set('prepare_shared_indexes', prepareSharedIndexes ? '1' : '0');
          prepareSharedIndexes = false;
        }
        if (publishing && sent === 0) setStatus('در حال آماده‌سازی و ارسال سفارش‌ها…');
        const response = await fetch(window.location.pathname + window.location.search, {
          method: 'POST', body: payload, credentials: 'same-origin', cache: 'no-store',
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        });
        const raw = await response.text();
        let result;
        try { result = JSON.parse(raw.replace(/^\uFEFF/, '').trim()); }
        catch (_) { throw new Error('پاسخ سرور قابل پردازش نیست (HTTP ' + response.status + ').'); }
        if (!response.ok || result.ok !== true) throw new Error(result.message || 'عملیات انجام نشد.');
        if (!publishing) {
          setStatus(result.message || 'دریافت سفارش‌ها انجام شد.', result.partial === true);
          await refreshCard();
          const refreshedButton = document.querySelector('.github-action-refresh button[type="submit"]');
          if (refreshedButton && result.has_updates !== true && result.has_failures !== true) {
            refreshedButton.disabled = true;
            refreshedButton.title = 'فعلاً سفارش یا خروجی جدیدی برای دریافت وجود ندارد.';
            window.setTimeout(() => {
              const currentButton = document.querySelector('.github-action-refresh button[type="submit"]');
              if (currentButton) { currentButton.disabled = false; currentButton.removeAttribute('title'); }
            }, 60000);
          }
          break;
        }
        sent += Number(result.published_count || 0);
        failed += Number(result.failed_count || 0);
        // Continue after every successful one-order batch. The next short request
        // confirms whether the queue is empty; do not rely only on a potentially
        // stale remaining-order count when several modules enqueue at once.
        keepGoing = Number(result.published_count || 0) > 0 && failed === 0;
        setStatus(keepGoing
          ? 'ارسال مرحله‌ای ادامه دارد؛ ' + sent + ' سفارش ثبت شد…'
          : (failed > 0
            ? 'ارسال متوقف شد؛ مجموع ' + sent + ' سفارش ثبت شد و یک سفارش ناموفق ماند. برای تلاش مجدد همین دکمه را دوباره بزنید.'
            : (sent > 0 ? 'ارسال کامل شد؛ مجموع ' + sent + ' سفارش در GitHub ثبت شد.' : (result.message || 'سفارش آماده‌ای برای ارسال وجود ندارد.'))));
        if (keepGoing) await new Promise(resolve => setTimeout(resolve, 120));
      }
      await refreshCard();
    } catch (error) {
      setStatus(error instanceof Error ? error.message : 'ارتباط با سرور برقرار نشد.', true);
    } finally {
      if (button) button.disabled = false;
      delete form.dataset.busy;
      }
  }, true);
})();