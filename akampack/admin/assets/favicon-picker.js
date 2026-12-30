(() => {
  'use strict';
  const init = () => {
    const form = document.querySelector('.settings-tab-panel[data-settings-panel="general"] .settings-form');
    if (!form) return;
    const zone = form.querySelector('.favicon-dropzone');
    const mediaId = form.querySelector('input[name="favicon_media_public_id"]');
    const remove = form.querySelector('input[name="remove_favicon"]');
    const deleteButton = form.querySelector('.favicon-delete-button');
    const dialog = form.querySelector('.favicon-picker-dialog');
    if (!zone || !mediaId || !remove || !deleteButton || !dialog) return;
    const search = dialog.querySelector('.favicon-picker-search');
    const status = dialog.querySelector('.favicon-picker-status');
    const grid = dialog.querySelector('.favicon-picker-grid');
    const more = dialog.querySelector('.favicon-picker-more');
    const close = dialog.querySelector('.favicon-picker-close');
    if (!search || !status || !grid || !more || !close) return;

    const setPreviewStatus = (message) => {
      let node = form.querySelector('.favicon-settings-status');
      if (!node) {
        node = document.createElement('p');
        node.className = 'hint favicon-settings-status';
        node.setAttribute('role', 'status');
        node.dataset.dynamic = '1';
        form.querySelector('.favicon-settings-control')?.append(node);
      }
      node.textContent = message;
    };
    const bindPreview = (image) => {
      image.addEventListener('error', () => {
        const fallback = image.dataset.fallbackSrc || '';
        if (fallback && image.src !== fallback) {
          image.dataset.fallbackSrc = '';
          image.src = fallback;
          return;
        }
        setPreviewStatus('تصویر فایکون از مسیر رسانه قابل‌خواندن نیست؛ وجود فایل عمومی و مجوز خواندن پوشه مدیا را بررسی کنید.');
      });
      image.addEventListener('load', () => {
        const node = form.querySelector('.favicon-settings-status[data-dynamic="1"]');
        if (node) node.remove();
      });
    };
    const savedPreview = zone.querySelector('.favicon-dropzone-image');
    if (savedPreview) bindPreview(savedPreview);

    let page = 1, totalPages = 1, term = '', loading = false;
    const render = (src) => {
      let img = zone.querySelector('.favicon-dropzone-image');
      let plus = zone.querySelector('.favicon-dropzone-plus');
      if (src) {
        if (!img) {
          img = document.createElement('img');
          img.className = 'favicon-dropzone-image';
          img.alt = 'پیش‌نمایش فایکون';
          bindPreview(img);
          zone.appendChild(img);
        }
        img.src = src;
        if (plus) plus.remove();
        deleteButton.hidden = false;
      } else {
        if (img) img.remove();
        if (!plus) {
          plus = document.createElement('span');
          plus.className = 'favicon-dropzone-plus';
          plus.setAttribute('aria-hidden', 'true');
          plus.textContent = '+';
          zone.appendChild(plus);
        }
        deleteButton.hidden = true;
      }
    };
    const safeUrl = (value) => {
      if (typeof value !== 'string' || value.length > 2048 || !value.startsWith('/') || value.startsWith('//')) return '';
      try {
        const url = new URL(value, window.location.href);
        return url.origin === window.location.origin ? url.href : '';
      } catch (_) { return ''; }
    };
    const load = async (reset) => {
      if (loading) return;
      loading = true;
      if (reset) { page = 1; grid.replaceChildren(); }
      status.textContent = 'در حال دریافت تصاویر…';
      more.hidden = true;
      try {
        const url = new URL('media-picker.php', window.location.href);
        url.searchParams.set('mime_type', 'image');
        url.searchParams.set('page', String(page));
        if (term) url.searchParams.set('search', term);
        const response = await fetch(url.href, {
          credentials: 'same-origin',
          cache: 'no-store',
          headers: {Accept: 'application/json'}
        });
        const contentType = response.headers.get('content-type') || '';
        if (!response.ok || !contentType.includes('application/json')) {
          throw new Error(response.status === 403
            ? 'دسترسی لازم برای مشاهده کتابخانه رسانه وجود ندارد.'
            : 'دریافت کتابخانه رسانه انجام نشد.');
        }
        const result = await response.json();
        if (!Array.isArray(result.items)) throw new Error(result.error || 'پاسخ کتابخانه رسانه معتبر نیست.');
        totalPages = Math.max(1, Number(result.total_pages) || 1);
        result.items.forEach((item) => {
          const src = safeUrl(item.media_url);
          if (!src || !['image/png', 'image/jpeg', 'image/webp'].includes(String(item.mime_type || ''))) return;
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'favicon-picker-item';
          const image = document.createElement('img');
          image.src = src;
          image.alt = '';
          image.loading = 'lazy';
          const label = document.createElement('span');
          label.textContent = String(item.name || 'تصویر');
          button.append(image, label);
          button.addEventListener('click', () => {
            mediaId.value = String(item.id || '');
            remove.checked = false;
            render(src);
            dialog.hidden = true;
            zone.focus();
          });
          grid.append(button);
        });
        status.textContent = Number(result.total)
          ? String(result.total) + ' تصویر در کتابخانه موجود است.'
          : 'تصویری پیدا نشد.';
        more.hidden = page >= totalPages;
      } catch (error) {
        status.textContent = error instanceof Error ? error.message : 'خطا در دریافت تصاویر.';
      } finally { loading = false; }
    };
    const open = () => {
      dialog.hidden = false;
      load(true);
      search.focus();
    };
    const dismiss = () => {
      dialog.hidden = true;
      zone.focus();
    };
    zone.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      open();
    });
    close.addEventListener('click', dismiss);
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dismiss(); });
    dialog.addEventListener('keydown', (event) => { if (event.key === 'Escape') dismiss(); });
    search.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') {
        event.preventDefault();
        term = search.value.trim();
        load(true);
      }
    });
    more.addEventListener('click', () => {
      if (!loading && page < totalPages) { page++; load(false); }
    });
    deleteButton.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      mediaId.value = '';
      remove.checked = true;
      render('');
    });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once:true});
  else init();
})();
