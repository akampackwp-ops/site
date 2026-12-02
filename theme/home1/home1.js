(() => {
  const cards = Array.from(document.querySelectorAll('#products [data-product]'));
  const detail = document.getElementById('home1-detail');
  const visual = document.getElementById('home1-detail-visual');
  if (!cards.length || !detail || !visual) return;

  const imageIndex = document.getElementById('home1-detail-index');
  const title = document.getElementById('home1-detail-title');
  const kicker = document.getElementById('home1-detail-kicker');
  const description = document.getElementById('home1-detail-description');
  const meta = document.getElementById('home1-detail-meta');
  const storyTitle = document.getElementById('home1-detail-story-title');
  const story = document.getElementById('home1-detail-story');
  const features = document.getElementById('home1-detail-features');
  const useTitle = document.getElementById('home1-detail-use-title');
  const useIntro = document.getElementById('home1-detail-use-intro');
  const uses = document.getElementById('home1-detail-uses');
  const specs = document.getElementById('home1-detail-specs');
  const finalTitle = document.getElementById('home1-detail-final-title');
  const finalCopy = document.getElementById('home1-detail-final-copy');
  const back = detail.querySelector('.home1-back');
  const header = document.querySelector('body > .header');

  const products = {
    poly: {
      title: 'فیلم پلی‌اتیلن',
      kicker: 'POLYETHYLENE FILM / 01',
      image: 'img/5.webp',
      description: 'راهکاری برای پوشش و بسته‌بندی محصولات با امکان تعریف رنگ، ضخامت و قابلیت چاپ متناسب با نوع مصرف و نیاز سفارش.',
      facts: [
        ['رنگ‌بندی', 'مشکی، آبی، قرمز، زرد و سبز'],
        ['چاپ سفارشی', 'قابل تعریف بر اساس سفارش'],
        ['فیلم مالچ', 'رنگ مشکی و نقره‌ای'],
        ['انتخاب مشخصات', 'متناسب با نوع کاربرد']
      ],
      storyTitle: 'پوششی متناسب با هویت و نیاز محصول',
      story: 'فیلم پلی‌اتیلن در طیفی از کاربردهای پوششی و بسته‌بندی به کار می‌رود. امکان انتخاب رنگ و تعریف چاپ سفارشی کمک می‌کند مشخصات سفارش با نوع محصول، شیوه عرضه و نیاز مصرف‌کننده هماهنگ شود.',
      features: [
        ['01', 'تنوع رنگ', 'انتخاب رنگ از میان گزینه‌های قابل تولید بر اساس سفارش'],
        ['02', 'امکان چاپ', 'قابلیت تعریف چاپ سفارشی برای سفارش‌های موردنیاز'],
        ['03', 'انتخاب کاربرد', 'تعیین مشخصات متناسب با نوع پوشش و مصرف']
      ],
      useTitle: 'از بسته‌بندی تا کاربردهای پوششی',
      useIntro: 'با توجه به نوع سفارش، فیلم پلی‌اتیلن می‌تواند در کاربردهای گوناگون پوششی و بسته‌بندی مورد استفاده قرار گیرد.',
      uses: ['صنایع غذایی', 'آب و نوشیدنی', 'بهداشتی و دارویی', 'کاربردهای کشاورزی'],
      specs: [
        ['01 / COLOR', 'رنگ‌های متنوع', 'مشکی، آبی، قرمز، زرد و سبز'],
        ['02 / PRINT', 'چاپ سفارشی', 'امکان چاپ بر اساس سفارش'],
        ['03 / MULCH', 'فیلم مالچ', 'رنگ مشکی و نقره‌ای'],
        ['04 / ORDER', 'سفارش‌سازی', 'تعریف مشخصات متناسب با مصرف']
      ],
      finalTitle: 'پوشش مناسب، از انتخاب درست آغاز می‌شود.',
      finalCopy: 'برای بررسی رنگ، ضخامت و قابلیت‌های قابل ارائه متناسب با سفارش خود، با کارشناسان آکام‌پک گفت‌وگو کنید.'
    },
    'stretch-clear': {
      title: 'فیلم استرچ شفاف',
      kicker: 'CLEAR STRETCH FILM / 02',
      image: 'img/4.webp',
      description: 'برای مهار و تثبیت بار روی پالت؛ با ویژگی‌های کشسانی و ساختار چندلایه برای کمک به حفظ یکپارچگی محموله در جابه‌جایی.',
      facts: [
        ['ساختار', 'پنج‌لایه، بر اساس مشخصات اعلام‌شده'],
        ['ازدیاد طول', 'بیش از ۲۵۰٪، اعلام‌شده'],
        ['پوشش‌دهی', 'تا ۵٫۵ متر با یک متر فیلم، اعلام‌شده'],
        ['کاربرد', 'تثبیت بار روی پالت']
      ],
      storyTitle: 'کشش مهندسی‌شده برای تثبیت مطمئن‌تر بار',
      story: 'فیلم استرچ شفاف برای پیچش پیرامون محموله و تثبیت آن روی پالت طراحی می‌شود. انتخاب ضخامت و میزان کشش مناسب باید با وزن و ابعاد بار، روش بسته‌بندی و شرایط حمل‌ونقل هماهنگ باشد.',
      features: [
        ['01', 'ساختار چندلایه', 'ساختار پنج‌لایه بر اساس مشخصات اعلام‌شده شرکت'],
        ['02', 'کشش بالا', 'ازدیاد طول بیش از ۲۵۰ درصد بر اساس مشخصات اعلام‌شده'],
        ['03', 'تثبیت پالت', 'کمک به یکپارچگی بار در انبارداری و حمل']
      ],
      useTitle: 'همراه محموله در مسیر انبار تا مقصد',
      useIntro: 'این محصول برای بسته‌بندی و تثبیت بارهایی کاربرد دارد که یکپارچگی آن‌ها در انبارداری، جابه‌جایی و توزیع اهمیت دارد.',
      uses: ['آب و نوشیدنی', 'صنایع غذایی', 'دارویی و بهداشتی', 'قطعات و کالاهای صنعتی'],
      specs: [
        ['01 / LAYERS', 'ساختار پنج‌لایه', 'بر اساس مشخصات اعلام‌شده شرکت'],
        ['02 / ELONGATION', 'بیش از ۲۵۰٪', 'ازدیاد طول اعلام‌شده'],
        ['03 / COVERAGE', 'تا ۵٫۵ متر', 'پوشش سطح پالت با یک متر فیلم، اعلام‌شده'],
        ['04 / FUNCTION', 'تثبیت بار', 'برای بسته‌بندی و مهار محموله روی پالت']
      ],
      finalTitle: 'تثبیت بار، با انتخاب مشخصات درست شروع می‌شود.',
      finalCopy: 'برای انتخاب ضخامت و مشخصات متناسب با وزن بار، ابعاد پالت و شرایط حمل، با کارشناسان آکام‌پک مشورت کنید.'
    },
    'stretch-color': {
      title: 'فیلم استرچ رنگی',
      kicker: 'COLORED STRETCH FILM / 03',
      image: 'img/3.webp',
      description: 'فیلمی برای بسته‌بندی و تثبیت بار با پوشش رنگی؛ مناسب کمک به تفکیک، شناسایی و دسته‌بندی محموله‌ها در انبار و مسیر توزیع.',
      facts: [
        ['پوشش', 'رنگی و قابل انتخاب بر اساس سفارش'],
        ['کاربرد', 'بسته‌بندی و تثبیت بار'],
        ['مدیریت محموله', 'کمک به تفکیک و شناسایی'],
        ['سفارش', 'تعریف مشخصات متناسب با مصرف']
      ],
      storyTitle: 'وقتی رنگ، بخشی از نظم بسته‌بندی است',
      story: 'در بعضی فرایندهای انبارداری و توزیع، تشخیص سریع محموله‌ها اهمیت دارد. فیلم استرچ رنگی در کنار وظیفه بسته‌بندی و تثبیت بار، می‌تواند به تفکیک بصری و شناسایی آسان‌تر بسته‌ها کمک کند.',
      features: [
        ['01', 'تفکیک بصری', 'کمک به دسته‌بندی و شناسایی محموله‌ها'],
        ['02', 'تثبیت بار', 'برای پیچش و مهار محموله روی پالت'],
        ['03', 'انتخاب سفارش', 'تعریف رنگ و مشخصات متناسب با نیاز مصرف']
      ],
      useTitle: 'برای نظم بیشتر در انبار و توزیع',
      useIntro: 'در خطوط تولید، انبارها و شبکه‌های توزیع، رنگ می‌تواند به‌عنوان یک نشانه بصری برای تشخیص و دسته‌بندی محموله‌ها استفاده شود.',
      uses: ['انبارداری', 'شبکه توزیع', 'صنایع غذایی', 'کالاهای صنعتی'],
      specs: [
        ['01 / COLOR', 'پوشش رنگی', 'انتخاب رنگ بر اساس گزینه‌های سفارش'],
        ['02 / FUNCTION', 'تثبیت بار', 'برای بسته‌بندی محموله روی پالت'],
        ['03 / IDENTIFY', 'شناسایی آسان‌تر', 'کمک به تفکیک بصری بسته‌ها'],
        ['04 / ORDER', 'مشخصات سفارشی', 'هماهنگ با نوع مصرف و سفارش']
      ],
      finalTitle: 'بسته‌بندی منظم‌تر، با انتخابی هماهنگ با فرایند شما.',
      finalCopy: 'برای بررسی رنگ و مشخصات قابل ارائه متناسب با روش انبارداری و توزیع خود، با کارشناسان آکام‌پک در ارتباط باشید.'
    },
    shrink: {
      title: 'فیلم شیرینک',
      kicker: 'SHRINK FILM / 04',
      image: 'img/2.webp',
      description: 'فیلم حرارتی برای ایجاد پوششی پیرامون محصولات؛ با مشخصاتی که باید با نوع کالا و تجهیزات بسته‌بندی هماهنگ باشد.',
      facts: [
        ['عملکرد', 'جمع‌شوندگی در اثر حرارت'],
        ['کاربرد', 'ایجاد پوشش پیرامون محصول'],
        ['خط تولید', 'راه‌اندازی‌شده در سال ۱۴۰۴'],
        ['ظرفیت اعلام‌شده', '۱۵ تن در روز']
      ],
      storyTitle: 'پوششی که با فرم محصول هماهنگ می‌شود',
      story: 'فیلم شیرینک با اعمال حرارت جمع می‌شود و پوششی پیرامون محصول ایجاد می‌کند. انتخاب نوع فیلم و تنظیمات فرایند باید با ابعاد و جنس کالا و همچنین دستگاه و تونل حرارتی مورد استفاده هماهنگ باشد.',
      features: [
        ['01', 'جمع‌شوندگی حرارتی', 'ایجاد پوشش پیرامون محصول با اعمال حرارت'],
        ['02', 'هماهنگی با تجهیزات', 'انتخاب مشخصات متناسب با دستگاه بسته‌بندی'],
        ['03', 'توسعه تولید', 'راه‌اندازی خط تولید شیرینک در سال ۱۴۰۴']
      ],
      useTitle: 'برای بسته‌بندی گروهی و پوشش محصولات',
      useIntro: 'فیلم شیرینک در بسته‌بندی محصولاتی کاربرد دارد که به پوشش حرارتی پیرامون کالا یا بسته‌های چندتایی نیاز دارند.',
      uses: ['آب و نوشیدنی', 'صنایع غذایی', 'محصولات بهداشتی', 'بسته‌های چندتایی'],
      specs: [
        ['01 / PROCESS', 'حرارتی', 'جمع‌شوندگی با اعمال حرارت'],
        ['02 / APPLICATION', 'پوشش محصول', 'ایجاد پوشش پیرامون کالا'],
        ['03 / LAUNCH', 'سال ۱۴۰۴', 'زمان راه‌اندازی خط تولید شیرینک'],
        ['04 / CAPACITY', '۱۵ تن در روز', 'ظرفیت اعلام‌شده شرکت']
      ],
      finalTitle: 'فیلم مناسب، با شناخت محصول و تجهیزات انتخاب می‌شود.',
      finalCopy: 'برای بررسی مشخصات متناسب با نوع کالا، ابعاد بسته و تجهیزات حرارتی، با کارشناسان آکام‌پک مشورت کنید.'
    }
  };

  let active = false;
  let busy = false;
  let activeImage = null;
  let placeholder = null;
  let savedScroll = 0;
  let headerInert = false;
  let siblingInert = [];
  let revealObserver = null;
  const revealTargets = Array.from(detail.querySelectorAll('.home1-story, .home1-detail-use, .home1-spec-section, .home1-detail-final'));

  function resetReveals() {
    if (revealObserver) revealObserver.disconnect();
    revealObserver = null;
    revealTargets.forEach((el) => {
      el.classList.add('home1-reveal');
      el.classList.remove('is-visible');
    });
  }

  function watchReveals() {
    if (!('IntersectionObserver' in window)) {
      revealTargets.forEach((el) => el.classList.add('is-visible'));
      return;
    }
    revealObserver = new IntersectionObserver((entries, observer) => {
      entries.forEach((entry) => {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-visible');
          observer.unobserve(entry.target);
        }
      });
    }, {threshold: 0.14});
    revealTargets.forEach((el) => revealObserver.observe(el));
  }

  function node(tag, className, value) {
    const el = document.createElement(tag);
    if (className) el.className = className;
    if (value !== undefined) el.textContent = value;
    return el;
  }

  function renderList(target, items, className, tagName) {
    target.replaceChildren();
    items.forEach((item) => {
      const el = node(tagName || 'div', className);
      if (Array.isArray(item)) {
        const small = node('small', '', item[0]);
        const strong = node('b', '', item[1]);
        const span = node('span', '', item[2]);
        el.append(small, strong);
        if (item[2]) el.append(span);
      } else {
        el.textContent = item;
      }
      target.append(el);
    });
  }

  function fill(key) {
    const p = products[key];
    if (!p) return;
    title.textContent = p.title;
    kicker.textContent = p.kicker;
    description.textContent = p.description;
    imageIndex.textContent = String(Object.keys(products).indexOf(key) + 1).padStart(2, '0') + ' / 04';
    storyTitle.textContent = p.storyTitle;
    story.textContent = p.story;
    useTitle.textContent = p.useTitle;
    useIntro.textContent = p.useIntro;
    finalTitle.textContent = p.finalTitle;
    finalCopy.textContent = p.finalCopy;
    resetReveals();
    renderList(meta, p.facts, 'home1-detail-metric');
    renderList(features, p.features, 'home1-detail-feature');
    renderList(uses, p.uses, 'home1-use-tag', 'span');
    renderList(specs, p.specs, 'home1-detail-spec');
  }

  function preserveScrollTo(top) {
    const root = document.documentElement;
    const old = root.style.scrollBehavior;
    root.style.scrollBehavior = 'auto';
    window.scrollTo(0, top);
    root.style.scrollBehavior = old;
  }

  function makePlaceholder(source) {
    const rect = source.getBoundingClientRect();
    const style = getComputedStyle(source);
    const el = document.createElement('span');
    el.setAttribute('aria-hidden', 'true');
    el.style.cssText = [
      'display:block',
      'flex:none',
      'width:' + rect.width + 'px',
      'height:' + rect.height + 'px',
      'margin-top:' + style.marginTop,
      'margin-right:' + style.marginRight,
      'margin-bottom:' + style.marginBottom,
      'margin-left:' + style.marginLeft
    ].join(';');
    return el;
  }

  function setInert(value) {
    if (header) {
      if (!value) header.inert = headerInert;
      else {
        headerInert = header.inert;
        header.inert = true;
      }
    }
    const siblings = Array.from(document.querySelectorAll('main > :not(#home1-detail)'));
    if (!value) {
      siblingInert.forEach((item) => { item.el.inert = item.inert; });
      siblingInert = [];
    } else {
      siblingInert = siblings.map((el) => ({el, inert: el.inert}));
      siblings.forEach((el) => { el.inert = true; });
    }
  }

  function moveImageToStage(source, card) {
    placeholder = makePlaceholder(source);
    source.parentNode.insertBefore(placeholder, source);
    source.classList.add('home1-moving-image');
    visual.append(source);
    activeImage = source;
  }

  function restoreImage() {
    if (!activeImage || !placeholder || !placeholder.parentNode) return;
    placeholder.parentNode.insertBefore(activeImage, placeholder);
    placeholder.remove();
    activeImage.classList.remove('home1-moving-image');
    activeImage = null;
    placeholder = null;
  }

  let sceneAnimations = [];

  function sceneElements() {
    return [header, ...Array.from(document.querySelectorAll('main > :not(#home1-detail)'))].filter(Boolean);
  }

  function clearSceneAnimations() {
    sceneAnimations.forEach((animation) => animation.cancel());
    sceneAnimations = [];
  }

  function animateProductCardsOut() {
    const productCards = Array.from(document.querySelectorAll('#products .product'));
    if (!productCards.length || matchMedia('(prefers-reduced-motion: reduce)').matches) return Promise.resolve();
    const animations = productCards.map((card, index) => card.animate([
      {opacity: 1, filter: 'blur(0px)', transform: 'translate3d(0,0,0) scale(1)'},
      {opacity: 0, filter: 'blur(5px)', transform: 'translate3d(0,78px,0) scale(.97)'}
    ], {duration: 660, delay: index * 145, easing: 'cubic-bezier(.55,0,.8,.35)', fill: 'forwards'}));
    return Promise.all(animations.map((animation) => animation.finished.catch(() => {})));
  }

  function animateSceneOut() {
    clearSceneAnimations();
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) return Promise.resolve();
    const animations = sceneElements().map((el, index) => {
      const isHeader = el === header;
      return el.animate([
        {opacity: 1, filter: 'blur(0px)', transform: 'translate3d(0,0,0) scale(1)'},
        {opacity: 0, filter: 'blur(' + (isHeader ? 11 : 8) + 'px)', transform: isHeader ? 'translate3d(0,-15px,0) scale(1.055)' : 'translate3d(0,18px,0) scale(1.018)'}
      ], {duration: isHeader ? 580 : 650, delay: isHeader ? 0 : Math.min(index * 35, 140), easing: 'cubic-bezier(.2,.72,.2,1)', fill: 'forwards'});
    });
    sceneAnimations = animations;
    return Promise.all(animations.map((animation) => animation.finished.catch(() => {})));
  }

  function animateDetailIn() {
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
      detail.style.opacity = '1';
      return Promise.resolve();
    }
    const sequence = [
      detail.querySelector('.home1-detail-topbar'),
      detail.querySelector('.home1-detail-copy'),
      detail.querySelector('.home1-detail-scroll'),
      detail.querySelector('.home1-story'),
      detail.querySelector('.home1-detail-use'),
      detail.querySelector('.home1-spec-section'),
      detail.querySelector('.home1-detail-final')
    ].filter(Boolean);
    detail.style.opacity = '1';
    const animations = sequence.map((el, index) => el.animate([
      {opacity: 0, filter: 'blur(7px)', transform: 'translate3d(0,58px,0)'},
      {opacity: 1, filter: 'blur(0)', transform: 'translate3d(0,0,0)'}
    ], {duration: 720, delay: index * 125, easing: 'cubic-bezier(.16,1,.3,1)', fill: 'both'}));
    return Promise.all(animations.map((animation) => animation.finished.catch(() => {})));
  }

  function animateSceneIn() {
    clearSceneAnimations();
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) return Promise.resolve();
    const animations = sceneElements().map((el, index) => {
      const isHeader = el === header;
      return el.animate([
        {opacity: 0, filter: 'blur(' + (isHeader ? 11 : 8) + 'px)', transform: isHeader ? 'translate3d(0,-15px,0) scale(1.055)' : 'translate3d(0,10px,0) scale(1.018)'},
        {opacity: 1, filter: 'blur(0px)', transform: 'translate3d(0,0,0) scale(1)'}
      ], {duration: isHeader ? 760 : 830, delay: isHeader ? 0 : Math.min(index * 48, 190), easing: 'cubic-bezier(.18,.75,.2,1)', fill: 'forwards'});
    });
    sceneAnimations = animations;
    return Promise.all(animations.map((animation) => animation.finished.catch(() => {})));
  }

  function animateFlip(element, from, to, duration) {
    if (!element || !from || !to || !element.animate || matchMedia('(prefers-reduced-motion: reduce)').matches) return Promise.resolve();
    const sx = from.width / Math.max(1, to.width);
    const sy = from.height / Math.max(1, to.height);
    const dx = from.left - to.left;
    const dy = from.top - to.top;
    const transform = 'translate3d(' + dx + 'px,' + dy + 'px,0) scale(' + sx + ',' + sy + ')';
    const animation = element.animate([
      {transformOrigin: 'top left', transform: transform},
      {transformOrigin: 'top left', transform: 'translate3d(0,0,0) scale(1,1)'}
    ], {duration, easing: 'cubic-bezier(.16,1,.3,1)', fill: 'both'});
    return animation.finished.catch(() => {}).then(() => animation.cancel());
  }

  async function open(card) {
    if (active || busy) return;
    const key = card.dataset.product;
    const product = products[key];
    const source = card.querySelector('img');
    if (!product || !source) return;

    busy = true;
    savedScroll = window.scrollY;
    const sourceRect = source.getBoundingClientRect();
    fill(key);
    detail.hidden = false;
    detail.setAttribute('aria-hidden', 'false');
    detail.classList.add('is-entered', 'home1-detail-preparing');
    detail.style.opacity = '1';

    moveImageToStage(source, card);
    setInert(true);
    preserveScrollTo(0);
    watchReveals();

    const targetRect = source.getBoundingClientRect();
    const movePromise = animateFlip(source, sourceRect, targetRect, 1180);
    await animateProductCardsOut();
    await animateSceneOut();
    await movePromise;
    await new Promise((resolve) => setTimeout(resolve, 180));
    document.body.classList.add('home1-product-mode');
    await animateDetailIn();

    active = true;
    busy = false;
  }

  async function close() {
    if (!active || busy || !activeImage) return;
    busy = true;
    const source = activeImage;
    const sourceRect = source.getBoundingClientRect();

    document.body.classList.remove('home1-product-mode');
    setInert(false);
    clearSceneAnimations();

    restoreImage();
    detail.classList.remove('is-entered', 'home1-detail-preparing');
    detail.setAttribute('aria-hidden', 'true');
    if (revealObserver) revealObserver.disconnect();
    revealObserver = null;
    preserveScrollTo(savedScroll);

    const targetRect = source.getBoundingClientRect();
    const movePromise = animateFlip(source, sourceRect, targetRect, 1180);
    const fadePromise = animateSceneIn();
    const detailFade = detail.animate([
      {opacity: 1, transform: 'translateY(0)'},
      {opacity: 0, transform: 'translateY(14px)'}
    ], {duration: 620, easing: 'cubic-bezier(.3,0,.7,1)', fill: 'forwards'});

    await Promise.all([
      movePromise,
      fadePromise,
      detailFade.finished.catch(() => {})
    ]);

    detailFade.cancel();
    detail.hidden = true;
    detail.style.removeProperty('opacity');
    detail.style.removeProperty('transform');
    active = false;
    busy = false;
  }

  document.body.classList.add('home1-gallery-ready');

  cards.forEach((card) => {
    card.addEventListener('click', () => open(card));
    card.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        open(card);
      }
    });
  });

  back.addEventListener('click', close);
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') close();
  });
})();