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
  const tools = document.querySelectorAll('body.page-editor .page-workbar-main > details.page-tool');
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
  tools.forEach((tool) => tool.addEventListener('toggle', () => {
    if (!tool.open) return;
    tools.forEach((other) => { if (other !== tool) other.open = false; });
    place(tool);
  }));
  document.addEventListener('pointerdown', (event) => {
    if (event.target.closest('body.page-editor .page-workbar-main > details.page-tool')) return;
    tools.forEach((tool) => { tool.open = false; });
  });
  const reposition = () => tools.forEach(place);
  window.addEventListener('resize', reposition, {passive:true});
  window.addEventListener('scroll', reposition, {passive:true, capture:true});
})();


/* Live SEO and readability assessment for the page editor. */
(() => {
  const panel=document.querySelector('.page-seo-popover');
  if(!panel)return;
  const keyword=document.querySelector('[name="seo_keyword"]');
  const seoTitle=document.querySelector('[name="seo_title"]');
  const description=document.querySelector('[name="seo_description"]');
  const pageTitle=document.getElementById('page-title-input');
  const source=document.querySelector('[name="source_json"]');
  const status=panel.querySelector('[data-seo-status]');
  const scoreNode=panel.querySelector('[data-seo-score]');
  const readNode=panel.querySelector('[data-readability-score]');
  const progress=panel.querySelector('[data-seo-progress]');
  const hint=panel.querySelector('[data-seo-hint]');
  if(!keyword||!seoTitle||!description||!status||!scoreNode||!readNode||!progress||!hint)return;
  const digits=n=>String(n).replace(/\d/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
  const words=s=>(s.match(/[\p{L}\p{N}]+/gu)||[]);
  const evaluate=()=>{
    const k=keyword.value.trim().toLocaleLowerCase('fa');
    const t=seoTitle.value.trim(),d=description.value.trim(),h=pageTitle?.value.trim()||'';
    const titleWords=words(t),descWords=words(d);
    const checks=[
      [!!k,10,'کلمه کلیدی تعیین نشده است.'],
      [!!t,10,'عنوان سئو خالی است.'],
      [t.length>=30&&t.length<=60,15,'طول عنوان سئو بهتر است بین ۳۰ تا ۶۰ نویسه باشد.'],
      [!!d,10,'توضیح سئو نوشته نشده است.'],
      [d.length>=120&&d.length<=160,15,'طول توضیح سئو بهتر است بین ۱۲۰ تا ۱۶۰ نویسه باشد.'],
      [!!k&&t.toLocaleLowerCase('fa').includes(k),15,'کلمه کلیدی در عنوان سئو استفاده نشده است.'],
      [!!k&&d.toLocaleLowerCase('fa').includes(k),10,'کلمه کلیدی در توضیح سئو استفاده نشده است.'],
      [!!h&&!!t&&t.toLocaleLowerCase('fa').includes(h.toLocaleLowerCase('fa').slice(0,Math.min(18,h.length))),5,'عنوان سئو با عنوان برگه هم‌راستا نیست.'],
      [titleWords.length>=4&&titleWords.length<=12,5,'عنوان سئو را کوتاه‌تر و روشن‌تر بنویسید.'],
      [descWords.length>=15&&descWords.length<=30,5,'توضیح سئو را با جمله‌ای روان و کامل بنویسید.']
    ];
    const total=checks.reduce((n,x)=>n+(x[0]?x[1]:0),0);
    const level=total===0?'سئو نشده':total<20?'ضعیف':total<40?'بد':total<70?'متوسط':total<90?'خوب':'عالی';
    status.textContent=level;status.className='seo-status '+(total===0?'is-none':total<20?'is-weak':total<40?'is-bad':total<70?'is-medium':total<90?'is-good':'is-excellent');
    scoreNode.textContent=digits(total);progress.style.width=total+'%';
    const issues=checks.filter(x=>!x[0]).map(x=>x[2]);
    hint.textContent=issues.length?issues.slice(0,3).join(' '):'تنظیمات پایه سئو کامل است؛ کیفیت محتوا و لینک‌سازی داخلی را هم بررسی کنید.';
    let textContent='';
    try{
      const data=JSON.parse(source?.value||'{}');
      const collect=value=>{if(typeof value==='string')textContent+=' '+value;else if(Array.isArray(value))value.forEach(collect);else if(value&&typeof value==='object')Object.values(value).forEach(collect);};
      collect(data.sections||[]);
    }catch(_){}
    const bodyWords=words(textContent);
    const sentences=textContent.split(/[.!؟?؛\n]+/).map(x=>words(x).length).filter(Boolean);
    const avg=sentences.length?bodyWords.length/sentences.length:0;
    const long=sentences.filter(n=>n>25).length;
    let readability=0;
    if(bodyWords.length)readability=30+(bodyWords.length>=100?20:bodyWords.length>=40?12:5)+(avg>=8&&avg<=20?30:avg<=25?18:8)+(long<=Math.max(1,sentences.length*.2)?20:8);
    readability=Math.max(0,Math.min(100,readability));
    readNode.textContent=digits(readability);
  };
  [keyword,seoTitle,description,pageTitle,source].filter(Boolean).forEach(el=>el.addEventListener('input',evaluate));
  evaluate();
})();
