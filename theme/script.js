document.documentElement.classList.add('js');

const menuToggle = document.querySelector('.menu-toggle');
const primaryNav = document.querySelector('#primary-nav');
const navBackdrop = document.querySelector('.nav-backdrop');
const navClose = document.querySelector('.nav-close');
const siteHeader = primaryNav?.closest('header');

const isFocusable = element => element.tabIndex >= 0 && !element.matches(':disabled') && element.getClientRects().length > 0 && getComputedStyle(element).visibility === 'visible' && !element.closest('[inert], [aria-hidden="true"]') && (!element.closest('details:not([open])') || element.closest('summary'));

const getFocusableElements = container => [...container.querySelectorAll('a[href], button, input, select, textarea, summary, audio[controls], video[controls], iframe, [contenteditable]:not([contenteditable="false"]), [tabindex]')]
  .filter(isFocusable);

const openDialog = (dialog, focusTarget) => {
  const previousFocus = document.activeElement;
  dialog.classList.add('is-open');
  dialog.setAttribute('aria-hidden', 'false');
  document.documentElement.classList.add('lightbox-open');
  const initialFocus = focusTarget && dialog.contains(focusTarget) && isFocusable(focusTarget)
    ? focusTarget
    : getFocusableElements(dialog)[0];
  initialFocus?.focus();
  return previousFocus;
};

const closeDialog = (dialog, previousFocus) => {
  dialog.classList.remove('is-open');
  dialog.setAttribute('aria-hidden', 'true');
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
    const arrowHandledByControl = event.target instanceof Element && event.target.closest('video, audio, input, textarea, select, [contenteditable]:not([contenteditable="false"]), [role="slider"], [role="spinbutton"]');
    if (!arrowHandledByControl) activeDialog.onArrow?.(event);
    return;
  }
  if (menuToggle?.getAttribute('aria-expanded') !== 'true') return;
  if (event.key === 'Tab') trapFocus(primaryNav, event);
  if (event.key === 'Escape') closeActiveMenu?.();
});

const bindDialogKeys = (dialog, close, onArrow) => {
  dialogKeyHandlers.push({ dialog, close, onArrow });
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
    menuToggle.setAttribute('aria-expanded', 'false');
    menuToggle.setAttribute('aria-label', 'باز کردن منو');
    if (restoreFocus) menuToggle.focus();
  };

  closeActiveMenu = () => closeMenu(true);

  const openMenu = () => {
    primaryNav.classList.add('is-open');
    siteHeader.classList.add('menu-open');
    document.documentElement.classList.add('menu-open');
    menuToggle.setAttribute('aria-expanded', 'true');
    menuToggle.setAttribute('aria-label', 'بستن منو');
    getFocusableElements(primaryNav)[0]?.focus();
  };

  menuToggle.addEventListener('click', () => {
    const isOpen = menuToggle.getAttribute('aria-expanded') === 'true';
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

const revealTargets = new Set(
  document.querySelectorAll('.reveal, .heading.split, .brand-grid')
);

/* Product and element-library pages reveal each major content group as one unit. */
if (document.body.classList.contains('reveal-page')) {
  document.querySelectorAll('main > section, main > .ribbon, body > footer')
    .forEach(item => revealTargets.add(item));
}

const revealItems = [...revealTargets];

if ('IntersectionObserver' in window) {
  let revealObserver;

  try {
    revealObserver = new IntersectionObserver(entries => {
      entries.forEach(entry => {
        if (entry.isIntersecting) {
          entry.target.classList.add('visible');
          revealObserver.unobserve(entry.target);
        }
      });
    }, { threshold: 0.01 });

    revealItems.forEach(item => {
      item.classList.add('reveal');
      revealObserver.observe(item);
    });

    /* Only enable hidden-before-reveal styling after observer setup succeeds. */
    document.documentElement.classList.add('reveal-ready');
  } catch (error) {
    revealObserver?.disconnect();
    revealItems.forEach(item => item.classList.add('reveal', 'visible'));
  }
} else {
  revealItems.forEach(item => item.classList.add('reveal', 'visible'));
}

const certificateButtons = [...document.querySelectorAll('.cert-grid figure > button')];
const lightbox = document.querySelector('#certificate-lightbox');

if (lightbox && certificateButtons.length &&
    lightbox.querySelector('.lightbox-body img') &&
    lightbox.querySelector('.lightbox-body') &&
    lightbox.querySelector('.lightbox-count') &&
    lightbox.querySelector('.lightbox-close') &&
    lightbox.querySelector('.lightbox-prev') &&
    lightbox.querySelector('.lightbox-next')) {
  const lightboxImage = lightbox.querySelector('.lightbox-body img');
  const lightboxContent = lightbox.querySelector('.lightbox-body');
  const lightboxCount = lightbox.querySelector('.lightbox-count');
  const closeButton = lightbox.querySelector('.lightbox-close');
  const previousButton = lightbox.querySelector('.lightbox-prev');
  const nextButton = lightbox.querySelector('.lightbox-next');
  let activeCertificate = 0;
  let previousFocus = null;
  let dragStartX = null;
  let dragPointerId = null;
  let dragged = false;

  const showCertificate = (index, direction = 0) => {
    const requestedIndex = Number(index);
    activeCertificate = Number.isInteger(requestedIndex)
      ? ((requestedIndex % certificateButtons.length) + certificateButtons.length) % certificateButtons.length
      : 0;
    const button = certificateButtons[activeCertificate];
    const image = button.querySelector('img');
    lightboxImage.classList.remove('slide-next', 'slide-prev');
    lightboxImage.src = image.src;
    lightboxImage.alt = image.alt;
    if (direction) {
      void lightboxImage.offsetWidth;
      lightboxImage.classList.add(direction > 0 ? 'slide-next' : 'slide-prev');
    }
    lightboxCount.textContent = `${activeCertificate + 1} / ${certificateButtons.length}`;
  };

  const openLightbox = index => {
    showCertificate(index);
    previousFocus = openDialog(lightbox, closeButton);
  };

  const closeLightbox = () => closeDialog(lightbox, previousFocus);

  certificateButtons.forEach((button, index) => {
    button.addEventListener('click', () => openLightbox(index));
  });

  closeButton.addEventListener('click', closeLightbox);
  previousButton.addEventListener('click', () => showCertificate(activeCertificate - 1, -1));
  nextButton.addEventListener('click', () => showCertificate(activeCertificate + 1, 1));

  lightboxContent.addEventListener('pointerdown', event => {
    if (event.target !== lightboxImage || (event.pointerType === 'mouse' && event.button !== 0)) return;
    dragStartX = event.clientX;
    dragPointerId = event.pointerId;
    lightboxContent.classList.remove('is-dragging');
    lightboxContent.setPointerCapture(event.pointerId);
    event.preventDefault();
  });

  lightboxContent.addEventListener('pointermove', event => {
    if (dragStartX === null || event.pointerId !== dragPointerId) return;
    if (Math.abs(event.clientX - dragStartX) > 6) {
      lightboxContent.classList.add('is-dragging');
    }
  });

  lightboxContent.addEventListener('pointerup', event => {
    if (dragStartX === null || event.pointerId !== dragPointerId) return;
    const distance = event.clientX - dragStartX;
    dragStartX = null;
    dragPointerId = null;
    lightboxContent.classList.remove('is-dragging');
    if (Math.abs(distance) < 50) return;
    dragged = true;
    if (distance < 0) showCertificate(activeCertificate + 1, 1);
    else showCertificate(activeCertificate - 1, -1);
  });

  const resetDrag = () => {
    dragStartX = null;
    dragPointerId = null;
    lightboxContent.classList.remove('is-dragging');
  };

  lightboxContent.addEventListener('pointercancel', resetDrag);
  lightboxContent.addEventListener('lostpointercapture', resetDrag);

  lightbox.addEventListener('click', event => {
    if (dragged) {
      dragged = false;
      return;
    }
    if (event.target === lightbox || event.target === lightboxContent) closeLightbox();
  });

  bindDialogKeys(lightbox, closeLightbox, event => {
    if (event.key === 'ArrowLeft') showCertificate(activeCertificate - 1, -1);
    if (event.key === 'ArrowRight') showCertificate(activeCertificate + 1, 1);
  });
}

// About video lightbox
const videoTrigger = document.querySelector('.video-play');
const videoLightbox = document.querySelector('#about-video');
const video = videoLightbox?.querySelector('video');
const closeVideoButton = videoLightbox?.querySelector(':scope > button:first-child');

if (videoTrigger && video && closeVideoButton) {
  let videoPreviousFocus = null;

  const closeVideo = () => {
    resetVideo(video);
    closeDialog(videoLightbox, videoPreviousFocus);
  };

  videoTrigger.addEventListener('click', () => {
    videoPreviousFocus = openDialog(videoLightbox, closeVideoButton);
    video.muted = false;
    video.volume = 1;
    playVideo(video);
  });

  closeVideoButton.addEventListener('click', closeVideo);
  bindBackdropClose(videoLightbox, closeVideo);

  bindDialogKeys(videoLightbox, closeVideo);
}

// Process feature image slider
const sliderRestarters = [];
const reducedMotionQuery = window.matchMedia?.('(prefers-reduced-motion: reduce)') ?? null;
const heroVideo = document.querySelector('.hero-media');
const syncHeroVideoMotion = () => {
  if (!heroVideo) return;
  if (reducedMotionQuery?.matches || document.hidden) heroVideo.pause();
  else {
    const playback = heroVideo.play();
    playback?.catch?.(() => {});
  }
};
if (reducedMotionQuery) {
  syncHeroVideoMotion();
  if (reducedMotionQuery.addEventListener) {
    reducedMotionQuery.addEventListener('change', syncHeroVideoMotion);
  } else {
    reducedMotionQuery.addListener?.(syncHeroVideoMotion);
  }
}
if (heroVideo) {
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) heroVideo.pause();
    else syncHeroVideoMotion();
  });
  window.addEventListener('pagehide', () => heroVideo.pause());
}
document.querySelectorAll('[data-slider]').forEach(slider => {
  const slides = [...slider.querySelectorAll('[data-slider-slides] img')];
  const dotsContainer = slider.querySelector('[data-slider-dots]');
  if (slides.length < 1 || !dotsContainer) return;

  const dots = slides.map((slide, i) => {
    const dot = document.createElement('button');
    dot.type = 'button';
    dot.className = 'slider-dot';
    dot.dataset.slideIndex = String(i);
    dot.setAttribute('aria-label', 'نمایش تصویر ' + (i + 1));
    return dot;
  });

  dotsContainer.replaceChildren(...dots);

  let active = Math.max(0, slides.findIndex(slide => slide.classList.contains('is-active')));
  let timer;

  const show = index => {
    active = (index + slides.length) % slides.length;
    slides.forEach((slide, i) => slide.classList.toggle('is-active', i === active));
    dots.forEach((dot, i) => {
      dot.classList.toggle('is-active', i === active);
      dot.setAttribute('aria-current', i === active ? 'true' : 'false');
    });
  };

  dotsContainer.addEventListener('click', event => {
    const dot = event.target.closest('.slider-dot');
    if (!dot || !dotsContainer.contains(dot)) return;
    const index = Number(dot.dataset.slideIndex);
    if (!Number.isInteger(index)) return;
    show(index);
    restart();
  });

  const section = slider.closest('.process') || slider.closest('.events') || slider;
  let inView = false;
  let isHovered = false;
  let isFocused = false;
  const stop = () => {
    clearInterval(timer);
    timer = null;
  };

  const restart = () => {
    stop();
    if (slides.length < 2 || !inView || isHovered || isFocused || document.hidden || reducedMotionQuery?.matches) return;
    timer = setInterval(() => show(active + 1), 5000);
  };

  slider.addEventListener('mouseenter', () => {
    isHovered = true;
    stop();
  });
  slider.addEventListener('mouseleave', () => {
    isHovered = false;
    restart();
  });
  slider.addEventListener('focusin', () => {
    isFocused = true;
    stop();
  });
  slider.addEventListener('focusout', event => {
    if (!slider.contains(event.relatedTarget)) {
      isFocused = false;
      restart();
    }
  });
  sliderRestarters.push(restart);

  if ('IntersectionObserver' in window) {
    const sectionObserver = new IntersectionObserver(entries => {
      inView = entries.some(entry => entry.isIntersecting);
      restart();
    }, { threshold: 0.15 });
    sectionObserver.observe(section);
  } else {
    inView = true;
    restart();
  }

  show(active);
});

document.addEventListener('visibilitychange', () => {
  sliderRestarters.forEach(restart => restart());
});

const handleReducedMotionChange = () => {
  sliderRestarters.forEach(restart => restart());
};
if (reducedMotionQuery?.addEventListener) {
  reducedMotionQuery.addEventListener('change', handleReducedMotionChange);
} else {
  reducedMotionQuery?.addListener?.(handleReducedMotionChange);
}

// Exhibition video gallery
const eventVideoPopup = document.querySelector('#event-video');
const eventVideos = [...(eventVideoPopup?.querySelectorAll('.video-list video') ?? [])];
const eventVideoClose = eventVideoPopup?.querySelector(':scope > button:first-child');
const eventVideoPrev = eventVideoPopup?.querySelector('.video-prev');
const eventVideoNext = eventVideoPopup?.querySelector('.video-next');

if (eventVideos.length && eventVideoClose && eventVideoPrev && eventVideoNext) {
  const eventVideoTriggers = document.querySelectorAll('.events-list article > button');
  let eventVideoPreviousFocus = null;
  let activeEventVideo = 0;

  const eventVideoDate = eventVideoPopup.querySelector('.video-date');

  const showEventVideo = index => {
    const requestedIndex = Number(index);
    activeEventVideo = Number.isInteger(requestedIndex)
      ? ((requestedIndex % eventVideos.length) + eventVideos.length) % eventVideos.length
      : 0;
    const activeTriggerDate = eventVideoTriggers[activeEventVideo]?.querySelector('small')?.textContent?.trim();
    if (eventVideoDate && activeTriggerDate) eventVideoDate.textContent = activeTriggerDate;
    eventVideos.forEach((video, i) => {
      if (i === activeEventVideo) {
        video.classList.add('is-active');
      } else {
        resetVideo(video);
        video.classList.remove('is-active');
      }
    });
    const activeVideo = eventVideos[activeEventVideo];
    playVideo(activeVideo);
  };

  const closeEventVideo = () => {
    eventVideos.forEach(resetVideo);
    closeDialog(eventVideoPopup, eventVideoPreviousFocus);
  };

  eventVideoTriggers.forEach((trigger, index) => trigger.addEventListener('click', () => {
    eventVideoPreviousFocus = openDialog(eventVideoPopup, eventVideoClose);
    showEventVideo(Number(trigger.dataset.videoIndex ?? index));
  }));

  eventVideoPrev.addEventListener('click', () => showEventVideo(activeEventVideo - 1));
  eventVideoNext.addEventListener('click', () => showEventVideo(activeEventVideo + 1));
  eventVideoClose.addEventListener('click', closeEventVideo);
  bindBackdropClose(eventVideoPopup, closeEventVideo);
  bindDialogKeys(eventVideoPopup, closeEventVideo, event => {
    if (event.key === 'ArrowLeft') showEventVideo(activeEventVideo - 1);
    if (event.key === 'ArrowRight') showEventVideo(activeEventVideo + 1);
  });
}

/* Element library interactions */
(() => {
  const getModalVideo = modal => modal.querySelector('video');
  let modalPreviousFocus = null;

  const closeModal = modal => {
    if (!modal) return;
    closeDialog(modal, modalPreviousFocus);
    modalPreviousFocus = null;
    const video = getModalVideo(modal);
    if (video) resetVideo(video);
  };

  const openModal = modal => {
    modalPreviousFocus = openDialog(modal, modal.querySelector('.lightbox-close'));
    const video = getModalVideo(modal);
    if (video) playVideo(video);
  };

  document.querySelectorAll('.video-lightbox[role="dialog"]').forEach(modal => {
    bindDialogKeys(modal, () => closeModal(modal));
    bindBackdropClose(modal, () => closeModal(modal));
  });

  document.addEventListener('click', event => {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) return;

    const opener = target.closest('[data-open]');
    if (opener) {
      const modal = document.getElementById(opener.dataset.open);
      if (modal?.classList.contains('video-lightbox')) {
        event.preventDefault();
        openModal(modal);
      }
      return;
    }

    const closer = target.closest('.lightbox-close');
    if (closer) {
      closeModal(closer.closest('.video-lightbox'));
      return;
    }

  });

  const button = document.getElementById('menuToggle');
  const nav = document.getElementById('mainNav');

  if (button && nav) {
    const header = button.closest('header');
    const setMenuState = opened => {
      nav.classList.toggle('open', opened);
      header?.classList.toggle('menu-open', opened);
      document.documentElement.classList.toggle('menu-open', opened);
      button.setAttribute('aria-expanded', String(opened));
      button.setAttribute('aria-label', opened ? 'بستن منو' : 'باز کردن منو');
      button.textContent = opened ? '×' : '☰';
    };

    button.addEventListener('click', () => {
      setMenuState(!nav.classList.contains('open'));
    });

    header?.addEventListener('click', event => {
      if (event.target === header && nav.classList.contains('open')) setMenuState(false);
    });

    nav.querySelectorAll('a').forEach(link => {
      link.addEventListener('click', () => setMenuState(false));
    });

    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && nav.classList.contains('open')) {
        setMenuState(false);
        button.focus();
      }
    });
  }

})();
