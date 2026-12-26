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
