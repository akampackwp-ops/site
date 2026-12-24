(() => {
  const title = document.getElementById('page-title-input');
  const area = document.querySelector('[data-page-slug]');
  if (!title || !area) return;

  const input = area.querySelector('#page-slug-input');
  const preview = area.querySelector('[data-page-slug-value]');
  const toggle = area.querySelector('[data-page-slug-edit]');
  const popover = area.querySelector('[data-page-slug-popover]');
  if (!input || !preview || !toggle || !popover) return;

  const makeSlug = (value) => value
    .normalize('NFC')
    .toLowerCase()
    .trim()
    .replace(/[\s\u00a0]+/gu, '-')
    .replace(/[^\p{L}\p{N}-]/gu, '-')
    .replace(/-+/g, '-')
    .replace(/^-|-$/g, '')
    .slice(0, 190)
    .replace(/-+$/g, '');

  let manualAddress = input.value.trim() !== '' && input.value.trim() !== makeSlug(title.value);
  let lastAutoSlug = manualAddress ? '' : input.value.trim();
  let editing = false;
  const showPreview = () => {
    preview.textContent = input.value || 'آدرس پس از واردکردن عنوان ساخته می‌شود';
  };
  const setAddress = (value) => {
    input.value = value;
    lastAutoSlug = value;
    showPreview();
  };

  if (!input.value && title.value.trim()) setAddress(makeSlug(title.value));

  document.addEventListener('cms:content-saved', (event) => {
    const detail = event.detail || {};
    const publicId = typeof detail.publicId === 'string' ? detail.publicId : '';
    if (!publicId) return;

    let viewLink = area.querySelector('[data-page-slug-view]');
    if (!viewLink) {
      viewLink = document.createElement('a');
      viewLink.className = 'page-tool-icon page-slug-view';
      viewLink.dataset.pageSlugView = '1';
      viewLink.target = '_blank';
      viewLink.rel = 'noopener';
      viewLink.setAttribute('aria-label', 'مشاهده برگه');
      viewLink.title = 'مشاهده برگه';
      const svgNamespace = 'http://www.w3.org/2000/svg';
      const svg = document.createElementNS(svgNamespace, 'svg');
      svg.setAttribute('viewBox', '0 0 24 24');
      svg.setAttribute('width', '18');
      svg.setAttribute('height', '18');
      svg.setAttribute('fill', 'none');
      svg.setAttribute('stroke', 'currentColor');
      svg.setAttribute('stroke-width', '1.8');
      svg.setAttribute('stroke-linecap', 'round');
      svg.setAttribute('stroke-linejoin', 'round');
      svg.setAttribute('aria-hidden', 'true');
      const path = document.createElementNS(svgNamespace, 'path');
      path.setAttribute('d', 'M2.5 12s3.5-7 9.5-7 9.5 7 9.5 7-3.5 7-9.5 7-9.5-7-9.5-7Z');
      const pupil = document.createElementNS(svgNamespace, 'circle');
      pupil.setAttribute('cx', '12');
      pupil.setAttribute('cy', '12');
      pupil.setAttribute('r', '3');
      svg.append(path, pupil);
      viewLink.append(svg);
      area.querySelector('.page-slug-tool')?.after(viewLink);
    }

    const pagePath = window.location.pathname;
    const suffix = '/admin/page-edit.php';
    if (!pagePath.endsWith(suffix)) return;
    const cmsBase = pagePath.slice(0, -suffix.length);
    if (detail.status === 'published') {
      const slug = input.value.trim();
      if (!slug) return;
      viewLink.href = viewLink.dataset.homepageView === '1'
        ? cmsBase + '/'
        : cmsBase + '/page/' + encodeURIComponent(slug) + '/';
    } else {
      viewLink.href = cmsBase + '/admin/content-preview.php?id=' + encodeURIComponent(publicId);
    }
  });

  title.addEventListener('input', () => {
    if (manualAddress) return;
    setAddress(makeSlug(title.value));
  });

  const normalizeManualInput = () => {
    const cursor = input.selectionStart;
    const beforeCursor = input.value.slice(0, cursor ?? input.value.length);
    const normalized = makeSlug(input.value);
    if (normalized !== input.value) {
      input.value = normalized;
      const nextCursor = makeSlug(beforeCursor).length;
      input.setSelectionRange(nextCursor, nextCursor);
    }
    showPreview();
  };

  input.addEventListener('input', (event) => {
    manualAddress = true;
    lastAutoSlug = '';
    // Do not rewrite the field while a Persian IME is composing a character.
    if (event.isComposing) return;
    normalizeManualInput();
  });
  input.addEventListener('compositionend', normalizeManualInput);

  toggle.addEventListener('click', () => {
    editing = !editing;
    popover.hidden = !editing;
    toggle.textContent = 'ویرایش آدرس';
    toggle.setAttribute('aria-expanded', editing ? 'true' : 'false');
    if (editing) {
      input.focus();
      input.select();
    } else {
      showPreview();
    }
  });

  document.addEventListener('pointerdown', (event) => {
    if (!editing || area.contains(event.target)) return;
    editing = false;
    popover.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    showPreview();
  });

  showPreview();
})();


/* Precisely align SEO and featured-image popovers with their own toolbar icons. */
(() => {
  const tools = document.querySelectorAll('body:is(.page-editor,.article-editor) .page-workbar-main > details.page-tool');
  const place = (tool) => {
    if (!tool.open) return;
    const trigger = tool.querySelector(':scope > summary');
    const popup = tool.querySelector(':scope > .page-tool-popover');
    if (!trigger || !popup) return;
    popup.classList.add('is-toolbar-positioned');
    const rect = trigger.getBoundingClientRect();
    const popupWidth = popup.getBoundingClientRect().width || 340;
    const left = Math.max(14, Math.min(window.innerWidth - popupWidth - 14, rect.left + rect.width / 2 - popupWidth / 2));
    popup.style.setProperty('top', (rect.bottom + 10) + 'px', 'important');
    popup.style.setProperty('left', left + 'px', 'important');
    popup.style.setProperty('right', 'auto', 'important');
    popup.style.setProperty('--popover-arrow-left', (rect.left + rect.width / 2 - left) + 'px');
  };
  tools.forEach((tool) => {
    const trigger = tool.querySelector(':scope > summary');
    trigger?.addEventListener('click', (event) => {
      event.preventDefault();
      const shouldOpen = !tool.open;
      tools.forEach((other) => { other.open = false; });
      if (shouldOpen) {
        tool.open = true;
        place(tool);
      }
    });
    tool.addEventListener('toggle', () => {
      if (!tool.open) return;
      tools.forEach((other) => { if (other !== tool) other.open = false; });
      place(tool);
    });
  });
  document.addEventListener('pointerdown', (event) => {
    if (event.target.closest('body:is(.page-editor,.article-editor) .page-workbar-main > details.page-tool')) return;
    tools.forEach((tool) => { tool.open = false; });
  });
  const reposition = () => tools.forEach(place);
  window.addEventListener('resize', reposition, {passive:true});
  window.addEventListener('scroll', reposition, {passive:true, capture:true});
})();
