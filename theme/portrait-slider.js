/* Section 09 portrait ticker — isolated component script */
(() => {
  const section = document.querySelector('.hero.hero-portraits[data-section-id="section-09"]');
  if (!section || section.dataset.portraitTickerReady === '1') return;
  const windowEl = section.querySelector('[data-portrait-window]');
  const track = section.querySelector('[data-portrait-track]');
  if (!windowEl || !track) return;

  const originals = [...track.querySelectorAll('.portrait')];
  if (originals.length !== 7) return;
  section.dataset.portraitTickerReady = '1';

  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const mobileQuery = window.matchMedia('(max-width: 760px)');
  const pauseDelay = 2800;
  const travelDuration = 1250;
  let visibleCount = mobileQuery.matches ? 2 : 4;
  let index = 0;
  let timer = 0;
  let paused = false;
  let inView = true;
  let stepSize = 0;
  let clones = [];

  const clearTimer = () => {
    if (timer) window.clearTimeout(timer);
    timer = 0;
  };
  const measure = () => {
    const first = track.querySelector('.portrait');
    if (!first) return;
    const style = getComputedStyle(track);
    stepSize = first.getBoundingClientRect().width + (parseFloat(style.columnGap || style.gap) || 0);
  };
  const setPosition = (animate) => {
    track.classList.toggle('is-resetting', !animate);
    track.style.transform = 'translate3d(' + (-index * stepSize) + 'px,0,0)';
    if (!animate) requestAnimationFrame(() => requestAnimationFrame(() => track.classList.remove('is-resetting')));
  };
  const rebuild = () => {
    clearTimer();
    clones.forEach(node => node.remove());
    clones = [];
    visibleCount = mobileQuery.matches ? 2 : 4;
    originals.forEach(node => track.append(node));
    clones = originals.slice(0, visibleCount).map(node => {
      const clone = node.cloneNode(true);
      clone.setAttribute('aria-hidden', 'true');
      clone.querySelectorAll('img').forEach(img => img.setAttribute('alt', ''));
      return clone;
    });
    clones.forEach(node => track.append(node));
    index = 0;
    measure();
    setPosition(false);
    schedule();
  };
  const advance = () => {
    if (paused || !inView || document.hidden || reduceMotion.matches) return;
    index += 1;
    setPosition(true);
    clearTimer();
    timer = window.setTimeout(() => {
      if (index >= originals.length) {
        index = 0;
        setPosition(false);
      }
      schedule();
    }, travelDuration + pauseDelay);
  };
  function schedule() {
    clearTimer();
    if (!paused && inView && !document.hidden && !reduceMotion.matches) {
      timer = window.setTimeout(advance, pauseDelay);
    }
  }
  const pause = () => { paused = true; clearTimer(); };
  const resume = () => { paused = false; schedule(); };

  section.addEventListener('mouseenter', pause);
  section.addEventListener('mouseleave', resume);
  section.addEventListener('focusin', pause);
  section.addEventListener('focusout', event => {
    if (!section.contains(event.relatedTarget)) resume();
  });
  document.addEventListener('visibilitychange', schedule);
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(entries => {
      inView = entries.some(entry => entry.isIntersecting);
      schedule();
    }, {threshold:0.1});
    observer.observe(section);
  }
  const onLayoutChange = () => rebuild();
  if (mobileQuery.addEventListener) mobileQuery.addEventListener('change', onLayoutChange);
  else mobileQuery.addListener(onLayoutChange);
  window.addEventListener('resize', () => {
    const oldStep = stepSize;
    measure();
    if (Math.abs(oldStep - stepSize) > 0.5) setPosition(false);
  });
  if (reduceMotion.addEventListener) reduceMotion.addEventListener('change', schedule);
  else reduceMotion.addListener(schedule);

  rebuild();
})();