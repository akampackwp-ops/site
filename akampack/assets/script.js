(() => {

/* FAQ accordions: animate answers and keep each list single-open. */
const faqPanelAnimations = new WeakMap();

const getFaqAnswerPanel = (details, summary) => {
  let panel = details.querySelector(':scope > .faq-answer-motion');
  if (panel) return panel;
  panel = document.createElement('div');
  panel.className = 'faq-answer-motion';
  panel.style.display = 'flow-root';
  [...details.childNodes].forEach(node => {
    if (node !== summary) panel.append(node);
  });
  details.append(panel);
  return panel;
};

const animateFaqAnswer = (details, summary, opening) => {
  const panel = getFaqAnswerPanel(details, summary);
  faqPanelAnimations.get(panel)?.cancel();
  if (opening) {
    details.removeAttribute('data-faq-state');
    details.open = true;
  } else {
    details.setAttribute('data-faq-state', 'closing');
  }

  const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
  if (reducedMotion || typeof panel.animate !== 'function') {
    if (!opening) {
      details.open = false;
      details.removeAttribute('data-faq-state');
    }
    panel.style.removeProperty('height');
    panel.style.removeProperty('opacity');
    panel.style.removeProperty('overflow');
    return;
  }

  const startHeight = opening ? 0 : panel.getBoundingClientRect().height;
  let endHeight = 0;
  if (opening) {
    panel.style.height = 'auto';
    endHeight = panel.getBoundingClientRect().height;
    panel.style.height = '0px';
  }
  panel.style.overflow = 'hidden';
  panel.style.height = `${startHeight}px`;
  panel.style.opacity = opening ? '0' : '1';

  const animation = panel.animate(
    [
      { height: `${startHeight}px`, opacity: opening ? 0 : 1 },
      { height: `${endHeight}px`, opacity: opening ? 1 : 0 }
    ],
    { duration: 260, easing: 'cubic-bezier(.22,.61,.36,1)', fill: 'forwards' }
  );
  faqPanelAnimations.set(panel, animation);
  animation.onfinish = () => {
    if (faqPanelAnimations.get(panel) !== animation) return;
    if (!opening) {
      details.open = false;
      details.removeAttribute('data-faq-state');
    }
    panel.style.removeProperty('height');
    panel.style.removeProperty('opacity');
    panel.style.removeProperty('overflow');
    faqPanelAnimations.delete(panel);
  };
};

document.addEventListener('click', event => {
  const summary = event.target instanceof Element
    ? event.target.closest('.faq-list details > summary')
    : null;
  if (!summary || event.__kavehFaqHandled) return;
  event.__kavehFaqHandled = true;

  const current = summary.parentElement;
  const list = summary.closest('.faq-list');
  if (!(current instanceof HTMLDetailsElement) || !list) return;

  event.preventDefault();
  if (current.open) {
    animateFaqAnswer(current, summary, false);
    return;
  }

  list.querySelectorAll(':scope > details[open]').forEach(item => {
    if (item === current) return;
    const itemSummary = item.querySelector(':scope > summary');
    if (itemSummary) animateFaqAnswer(item, itemSummary, false);
  });
  animateFaqAnswer(current, summary, true);
}, true);


document.documentElement.classList.add('js');

/* Internal section links resolve to class targets; future CMS anchors can be assigned later. */
document.addEventListener('click', event => {
  const link = event.target instanceof Element ? event.target.closest('a[href^="#"]') : null;
  if (!link) return;
  let targetName = link.getAttribute('href').slice(1);
  try { targetName = decodeURIComponent(targetName); } catch (_) { return; }
  if (!targetName) return;
  const targetAliases = {
    top: 'sitehead',
    industries: 'people',
    markets: 'customers',
    shop: 'paper-products'
  };
  const target = document.getElementById(targetName)
    || document.getElementsByClassName(targetName)[0]
    || document.getElementsByClassName(targetAliases[targetName] || '__missing_target__')[0];
  if (!target) return;
  event.preventDefault();
  history.pushState(null, '', link.getAttribute('href'));
  target.scrollIntoView({ behavior: 'smooth', block: 'start' });
});


const menuToggle = document.querySelector('.menu-toggle');
const primaryNav = document.querySelector('.primary-nav');
const navBackdrop = document.querySelector('.nav-backdrop');
const navClose = document.querySelector('.nav-close');
const siteHeader = primaryNav?.closest('header');

const isFocusable = element => element.tabIndex >= 0 && !element.matches(':disabled') && element.getClientRects().length > 0 && getComputedStyle(element).visibility === 'visible' && (!element.closest('details:not([open])') || element.closest('summary'));

const getFocusableElements = container => [...container.querySelectorAll('a[href], button, input, select, textarea, summary, audio[controls], video[controls], iframe, [contenteditable]:not([contenteditable="false"]), [tabindex]')]
  .filter(isFocusable);

const openDialog = (dialog, focusTarget) => {
  const previousFocus = document.activeElement;
  dialog.classList.add('is-open');
  document.documentElement.classList.add('lightbox-open');
  const initialFocus = focusTarget && dialog.contains(focusTarget) && isFocusable(focusTarget)
    ? focusTarget
    : getFocusableElements(dialog)[0];
  initialFocus?.focus();
  return previousFocus;
};

const closeDialog = (dialog, previousFocus) => {
  dialog.classList.remove('is-open');
  document.documentElement.classList.remove('lightbox-open');
  if (previousFocus?.isConnected && isFocusable(previousFocus)) previousFocus.focus();
};

const dialogKeyHandlers = [];
let closeActiveMenu = null;
document.addEventListener('keydown', event => {
  if (event.defaultPrevented || event.isComposing) return;
  const activeDialog = dialogKeyHandlers.find(({ dialog }) => dialog.classList.contains('is-open'));
  if (activeDialog) {
    if (event.key === 'Tab') {
      trapFocus(activeDialog.dialog, event);
      return;
    }
    if (event.key === 'Escape') {
      activeDialog.close();
      return;
    }
    const arrowHandledByControl = event.target instanceof Element && event.target.closest('video, audio, input, textarea, select, [contenteditable]:not([contenteditable="false"])');
    if (!arrowHandledByControl) activeDialog.onArrow?.(event);
    return;
  }
  if (event.key === 'Tab' && siteHeader?.classList.contains('menu-open')) {
    trapFocus(primaryNav, event);
    return;
  }
  if (event.key === 'Escape') closeActiveMenu?.();
});

const bindDialogKeys = (dialog, close, onArrow) => {
  dialogKeyHandlers.push({ dialog, close, onArrow });
  dialog.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    event.preventDefault();
    event.stopPropagation();
    close();
  });
};

const bindBackdropClose = (dialog, close) => {
  dialog.addEventListener('click', event => {
    if (event.target === dialog) close();
  });
};

const resetVideo = video => {
  video.pause();
  try {
    video.currentTime = 0;
  } catch (_) {}
};

const playVideo = video => {
  let playback;
  try {
    playback = video.play();
  } catch (_) {
    video.controls = true;
    return;
  }
  if (playback && typeof playback.catch === 'function') playback.catch(() => {
    video.controls = true;
  });
};

const trapFocus = (container, event) => {
  if (event.key !== 'Tab') return;
  const focusable = getFocusableElements(container);
  if (!focusable.length) {
    event.preventDefault();
    return;
  }
  const first = focusable[0];
  const last = focusable[focusable.length - 1];
  const activeIsFocusable = focusable.includes(document.activeElement);
  if (event.shiftKey && (document.activeElement === first || !activeIsFocusable)) {
    event.preventDefault();
    last.focus();
  } else if (!event.shiftKey && (document.activeElement === last || !activeIsFocusable)) {
    event.preventDefault();
    first.focus();
  }
};

if (menuToggle && primaryNav && siteHeader) {
  const closeMenu = (restoreFocus = false) => {
    primaryNav.classList.remove('is-open');
    siteHeader.classList.remove('menu-open');
    document.documentElement.classList.remove('menu-open');
    if (restoreFocus) menuToggle.focus();
  };

  closeActiveMenu = () => closeMenu(true);

  const openMenu = () => {
    primaryNav.classList.add('is-open');
    siteHeader.classList.add('menu-open');
    document.documentElement.classList.add('menu-open');
    getFocusableElements(primaryNav)[0]?.focus();
  };

  menuToggle.addEventListener('click', () => {
    const isOpen = siteHeader?.classList.contains('menu-open');
    if (isOpen) closeMenu();
    else openMenu();
  });

  navBackdrop?.addEventListener('click', () => closeMenu(true));
  navClose?.addEventListener('click', () => closeMenu(true));
  primaryNav.querySelectorAll('a').forEach(link => {
    link.addEventListener('click', () => closeMenu());
  });

  window.addEventListener('resize', () => {
    if (window.innerWidth > 1000) closeMenu();
  });
}

})();




















/* Section 09 portrait slider — isolated, supports any number of images */
(() => {
  const section = document.querySelector('.hero.hero-portraits[data-section-id="section-09"]');
  if (!section || section.dataset.portraitSliderInitialized === '1') return;
  const rail = section.querySelector('[data-portrait-slider]');
  const track = section.querySelector('[data-portrait-track]');
  const dotsHost = section.querySelector('[data-portrait-dots]');
  const sliderWindow = section.querySelector('[data-portrait-window]');
  const prevButton = section.querySelector('[data-portrait-prev]');
  const nextButton = section.querySelector('[data-portrait-next]');
  if (!rail || !track) return;

  // Ignore any static accessibility clones already present in the authored HTML.
  const originals = [...track.querySelectorAll(':scope > .portrait:not([aria-hidden="true"])')];
  const count = originals.length;
  if (!count) return;
  // The slider owns its loop clones; discard markup-provided duplicates before rebuilding.
  track.replaceChildren(...originals);
  section.dataset.portraitSliderInitialized = '1';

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