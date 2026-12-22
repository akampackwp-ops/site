(() => {
  const title = document.getElementById('page-title-input');
  const area = document.querySelector('[data-page-slug]');
  if (!title || !area) return;

  const input = area.querySelector('#page-slug-input');
  const preview = area.querySelector('[data-page-slug-value]');
  const toggle = area.querySelector('[data-page-slug-edit]');
  const popover = area.querySelector('[data-page-slug-popover]');
  if (!input || !preview || !toggle || !popover) return;

  const letters = {
    'ا':'a','آ':'a','أ':'a','إ':'e','ب':'b','پ':'p','ت':'t','ث':'s','ج':'j',
    'چ':'ch','ح':'h','خ':'kh','د':'d','ذ':'z','ر':'r','ز':'z','ژ':'zh',
    'س':'s','ش':'sh','ص':'s','ض':'z','ط':'t','ظ':'z','ع':'a','غ':'gh',
    'ف':'f','ق':'gh','ک':'k','ك':'k','گ':'g','ل':'l','م':'m','ن':'n',
    'و':'v','ؤ':'o','ه':'h','ة':'h','ی':'i','ي':'i','ئ':'i'
  };
  const digits = {'۰':'0','۱':'1','۲':'2','۳':'3','۴':'4','۵':'5','۶':'6','۷':'7','۸':'8','۹':'9',
    '٠':'0','١':'1','٢':'2','٣':'3','٤':'4','٥':'5','٦':'6','٧':'7','٨':'8','٩':'9'};

  const makeSlug = (value) => {
    let result = '';
    for (const char of value.normalize('NFKD').toLowerCase()) {
      if (/\p{M}/u.test(char)) continue;
      if (letters[char]) result += letters[char];
      else if (digits[char]) result += digits[char];
      else if (/[a-z0-9]/.test(char)) result += char;
      else result += '-';
    }
    return result.replace(/-+/g, '-').replace(/^-|-$/g, '').slice(0, 190).replace(/-+$/g, '');
  };

  let manualAddress = false;
  let editing = false;
  const initialTitle = title.value;
  const showPreview = () => {
    preview.textContent = input.value || 'آدرس پس از واردکردن عنوان ساخته می‌شود';
  };
  const setAddress = (value) => {
    input.value = value;
    showPreview();
  };

  if (!input.value && title.value.trim()) setAddress(makeSlug(title.value));

  title.addEventListener('input', () => {
    if (manualAddress) return;
    setAddress(makeSlug(title.value));
  });

  input.addEventListener('input', () => {
    manualAddress = true;
    showPreview();
  });

  toggle.addEventListener('click', () => {
    editing = !editing;
    popover.hidden = !editing;
    toggle.textContent = 'ویرایش آدرس';
    toggle.setAttribute('aria-expanded', editing ? 'true' : 'false');
    if (editing) {
      manualAddress = true;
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

  if (initialTitle && input.value) showPreview();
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
