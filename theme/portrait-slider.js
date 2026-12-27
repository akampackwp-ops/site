/* Section 09 portrait slider — isolated, supports any number of images */
(() => {
  const section = document.querySelector('.hero.hero-portraits[data-section-id="section-09"]');
  if (!section || section.dataset.portraitSliderReady === '1') return;
  const rail = section.querySelector('[data-portrait-slider]');
  const track = section.querySelector('[data-portrait-track]');
  const dotsHost = section.querySelector('[data-portrait-dots]');
  const sliderWindow = section.querySelector('[data-portrait-window]');
  const prevButton = section.querySelector('[data-portrait-prev]');
  const nextButton = section.querySelector('[data-portrait-next]');
  if (!rail || !track) return;

  const originals = [...track.querySelectorAll(':scope > .portrait')];
  const count = originals.length;
  if (!count) return;
  section.dataset.portraitSliderReady = '1';

  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const mobileQuery = window.matchMedia('(max-width: 760px)');
  const pauseDelay = 1550;
  const travelDuration = 1080;
  let visibleCount = mobileQuery.matches ? 2 : 4;
  let index = count;
  let timer = 0;
  let paused = false;
  let inView = true;
  let stepSize = 0;
  let transitionTimer = 0;
  let beforeClones = [];
  let afterClones = [];
  let dots = [];
  let dragState = null;
  let suppressClickUntil = 0;

  const clearTimer = () => { if (timer) clearTimeout(timer); timer = 0; };
  const measure = () => {
    const first = track.querySelector('.portrait');
    if (!first) return;
    const style = getComputedStyle(track);
    stepSize = first.getBoundingClientRect().width + (parseFloat(style.columnGap || style.gap) || 0);
  };
  const setPosition = animate => {
    track.classList.toggle('is-resetting', !animate);
    track.style.transform = 'translate3d(' + (-index * stepSize) + 'px,0,0)';
    if (!animate) requestAnimationFrame(() => requestAnimationFrame(() => track.classList.remove('is-resetting')));
  };
  const updateDots = () => {
    const active = ((index - count) % count + count) % count;
    dots.forEach((dot, i) => {
      dot.classList.toggle('is-active', i === active);
      dot.setAttribute('aria-current', i === active ? 'true' : 'false');
    });
  };
  const finishMove = () => {
    if (index >= count * 2) index = count;
    if (index < count) index = count * 2 - 1;
    setPosition(false);
    updateDots();
    schedule();
  };
  const move = direction => {
    if (count < 2) return;
    clearTimer();
    if (transitionTimer) clearTimeout(transitionTimer);
    index += direction;
    setPosition(true);
    updateDots();
    transitionTimer = window.setTimeout(finishMove, travelDuration + 40);
  };
  function schedule() {
    clearTimer();
    if (!paused && inView && !document.hidden && !reduceMotion.matches && count > 1) {
      timer = window.setTimeout(() => move(1), pauseDelay);
    }
  }
  const pause = () => { paused = true; clearTimer(); };
  const resume = () => { paused = false; schedule(); };

  const rebuild = () => {
    clearTimer();
    if (transitionTimer) clearTimeout(transitionTimer);
    beforeClones.forEach(node => node.remove());
    afterClones.forEach(node => node.remove());
    visibleCount = mobileQuery.matches ? 2 : 4;
    beforeClones = originals.map(node => node.cloneNode(true));
    afterClones = originals.map(node => node.cloneNode(true));
    beforeClones.concat(afterClones).forEach(node => {
      node.setAttribute('aria-hidden', 'true');
      node.querySelectorAll('img').forEach(img => img.setAttribute('alt', ''));
    });
    beforeClones.reverse().forEach(node => track.prepend(node));
    afterClones.forEach(node => track.append(node));
    index = count;
    measure();
    setPosition(false);
    dotsHost.replaceChildren();
    dots = originals.map((_, i) => {
      const dot = document.createElement('button');
      dot.type = 'button';
      dot.className = 'portrait-dot' + (i === 0 ? ' is-active' : '');
      dot.setAttribute('aria-label', 'نمایش تصویر ' + (i + 1));
      dot.addEventListener('click', () => {
        if (transitionTimer) clearTimeout(transitionTimer);
        index = count + i;
        setPosition(true);
        updateDots();
        transitionTimer = window.setTimeout(finishMove, travelDuration + 40);
        clearTimer();
      });
      dotsHost.append(dot);
      return dot;
    });
    updateDots();
    schedule();
  };

  prevButton?.addEventListener('click', () => move(-1));
  nextButton?.addEventListener('click', () => move(1));
  if (sliderWindow) {
    sliderWindow.addEventListener('dragstart', event => event.preventDefault());
    sliderWindow.addEventListener('click', event => {
      if (Date.now() < suppressClickUntil) {
        event.preventDefault();
        event.stopPropagation();
      }
    }, true);
    sliderWindow.addEventListener('pointerdown', event => {
      if (event.button !== 0 || event.target.closest('button')) return;
      if (count < 2 || !stepSize) return;
      clearTimer();
      if (transitionTimer) clearTimeout(transitionTimer);
      track.classList.add('is-dragging');
      dragState = {
        pointerId: event.pointerId,
        startX: event.clientX,
        deltaX: 0,
        baseX: -index * stepSize,
        moved: false,
        pointerType: event.pointerType
      };
      sliderWindow.setPointerCapture?.(event.pointerId);
      pause();
    });
    sliderWindow.addEventListener('pointermove', event => {
      if (!dragState || dragState.pointerId !== event.pointerId) return;
      const delta = event.clientX - dragState.startX;
      dragState.deltaX = delta;
      if (Math.abs(delta) > 5) dragState.moved = true;
      if (dragState.moved) {
        track.style.transform = 'translate3d(' + (dragState.baseX + delta) + 'px,0,0)';
      }
    });
    const endDrag = event => {
      if (!dragState || (event && dragState.pointerId !== event.pointerId)) return;
      const state = dragState;
      dragState = null;
      track.classList.remove('is-dragging');
      if (state.moved) {
        suppressClickUntil = Date.now() + 350;
        const steps = Math.max(1, Math.min(count - 1, Math.round(Math.abs(state.deltaX) / stepSize)));
        index += state.deltaX < 0 ? steps : -steps;
        setPosition(true);
        updateDots();
        transitionTimer = window.setTimeout(finishMove, travelDuration + 40);
      } else {
        setPosition(true);
      }
      if (state.pointerType === 'touch' || state.pointerType === 'pen') {
        window.setTimeout(resume, 500);
      }
    };
    sliderWindow.addEventListener('pointerup', endDrag);
    sliderWindow.addEventListener('pointercancel', endDrag);
    sliderWindow.addEventListener('lostpointercapture', endDrag);
  }
  rail.addEventListener('mouseenter', pause);
  rail.addEventListener('mouseleave', resume);
  rail.addEventListener('focusin', pause);
  rail.addEventListener('focusout', event => { if (!rail.contains(event.relatedTarget)) resume(); });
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