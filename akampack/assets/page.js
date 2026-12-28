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


/* Page-only interactions. Loaded only for published pages. */
/* Keep lightboxes operational even if the global site script fails to initialize. */
const pageDialogFocus = new WeakMap();
const pageOpenDialog = (dialog, focusTarget) => {
  const previous = document.activeElement;
  if (!dialog) return previous;
  pageDialogFocus.set(dialog, previous);
  dialog.classList.add('is-open');
  dialog.setAttribute('aria-hidden', 'false');
  document.documentElement.classList.add('lightbox-open');
  const target = focusTarget || dialog.querySelector('button, a[href], video[controls], [tabindex]');
  target?.focus?.();
  return previous;
};
const pageCloseDialog = (dialog, previous) => {
  if (!dialog) return;
  dialog.classList.remove('is-open');
  dialog.setAttribute('aria-hidden', 'true');
  const restoreFocus = previous || pageDialogFocus.get(dialog);
  pageDialogFocus.delete(dialog);
  if (!document.querySelector('.certificate-lightbox.is-open, .video-popup.is-open, .events-video.is-open, .video-lightbox.is-open, .lightbox.is-open')) {
    document.documentElement.classList.remove('lightbox-open');
  }
  if (restoreFocus?.isConnected) restoreFocus.focus?.();
};
const pageResetVideo = video => {
  if (!video) return;
  video.pause();
  try { video.currentTime = 0; } catch (_) {}
};
const pagePlayVideo = video => {
  if (!video) return;
  try {
    const playback = video.play();
    playback?.catch?.(() => { video.controls = true; });
  } catch (_) { video.controls = true; }
};
const pageBindDialogKeys = (dialog, close, onArrow) => {
  if (!dialog) return;
  dialog.addEventListener('keydown', event => {
    if (event.key === 'Escape') {
      event.preventDefault();
      close();
      return;
    }
    if (event.key === 'Tab') {
      const focusable = [...dialog.querySelectorAll('a[href], button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), video[controls], [tabindex]:not([tabindex="-1"])')]
        .filter(element => element.getClientRects().length > 0 && getComputedStyle(element).visibility !== 'hidden');
      if (!focusable.length) {
        event.preventDefault();
        return;
      }
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && (document.activeElement === first || !dialog.contains(document.activeElement))) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && (document.activeElement === last || !dialog.contains(document.activeElement))) {
        event.preventDefault();
        first.focus();
      }
      return;
    }
    if ((event.key === 'ArrowLeft' || event.key === 'ArrowRight')
      && !(event.target instanceof Element && event.target.closest('video, input, textarea, select, [contenteditable="true"]'))) {
      onArrow?.(event);
    }
  });
};
const pageBindBackdropClose = (dialog, close) => {
  if (!dialog) return;
  dialog.addEventListener('click', event => {
    if (event.target === dialog) close();
  });
};
document.addEventListener('keydown', event => {
  if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) return;
  const dialog = [...document.querySelectorAll('.certificate-lightbox.is-open, .video-popup.is-open, .events-video.is-open, .video-lightbox.is-open, .lightbox.is-open')].at(-1);
  if (!dialog) return;
  event.preventDefault();
  event.stopImmediatePropagation();
  pageCloseDialog(dialog);
  const video = dialog.querySelector('video');
  if (video) pageResetVideo(video);
}, true);

const runPageFeature = (name, setup) => {
  try {
    setup();
  } catch (error) {
    console.error('[page-interactions] ' + name + ' failed:', error);
  }
};

/* Native mobile navigation used by the element library. */
document.querySelectorAll('details.mobilenav').forEach(menu => {
  menu.addEventListener('click', event => {
    if (event.target instanceof Element && event.target.closest('a')) {
      menu.removeAttribute('open');
    }
  });
});

document.addEventListener('click', event => {
  if (!(event.target instanceof Node)) return;
  document.querySelectorAll('details.mobilenav[open]').forEach(menu => {
    if (!menu.contains(event.target)) menu.removeAttribute('open');
  });
});

document.addEventListener('keydown', event => {
  if (event.key !== 'Escape') return;
  document.querySelectorAll('details.mobilenav[open]').forEach(menu => {
    menu.removeAttribute('open');
    menu.querySelector('summary')?.focus();
  });
});

window.addEventListener('resize', () => {
  if (window.innerWidth > 680) {
    document.querySelectorAll('details.mobilenav[open]').forEach(menu => {
      menu.removeAttribute('open');
    });
  }
});

runPageFeature('reveal', () => {
const revealTargets = new Set(
  document.querySelectorAll('.reveal, .heading.split, .brand-grid')
);

/* Reveal is assigned in markup to primary content groups, never section boundaries or site chrome. */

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

});

runPageFeature('certificate-lightbox', () => {
const certificateButtons = [...document.querySelectorAll('.cert-grid figure > button, .cert-grid figure > a, .cert-grid figure > img, .trophy-grid figure > button, .trophy-grid figure > a, .trophy-grid figure > img, .trophies figure > button, .trophies figure > a, .trophies figure > img, .awards-grid figure > button, .awards-grid figure > a, .awards-grid figure > img, [data-lightbox] img, img[data-lightbox]')];
let lightbox = document.querySelector('.certificate-lightbox');
if (lightbox && (!lightbox.querySelector('.lightbox-body img') || !lightbox.querySelector('.lightbox-body'))) {
  lightbox.remove();
  lightbox = null;
}
if (!lightbox && certificateButtons.length) {
  const template = document.createElement('template');
  template.innerHTML = `<div class="lightbox certificate-lightbox" aria-hidden="true">
  <button class="lightbox-close" type="button">
    <svg viewBox="0 0 24 24"><path d="M18 6 6 18M6 6l12 12"></path></svg>
  </button>
  <button class="lightbox-prev" type="button">
    <svg viewBox="0 0 24 24"><path d="m15 18-6-6 6-6"></path></svg>
  </button>
  <figure class="lightbox-body">
    <img alt="" src="">
  </figure>
  <button class="lightbox-next" type="button">
    <svg viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"></path></svg>
  </button>
  <span class="lightbox-count"></span>
</div>`;
  lightbox = template.content.firstElementChild;
  document.body.append(lightbox);
}
if (lightbox && certificateButtons.length && lightbox.querySelector('.lightbox-body img') && lightbox.querySelector('.lightbox-body')) {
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
    const image = button.matches('img') ? button : button.querySelector('img');
    if (!image) return;
    lightboxImage.classList.remove('slide-next', 'slide-prev');
    lightboxImage.src = image.src;
    lightboxImage.alt = image.alt;
    if (direction) {
      void lightboxImage.offsetWidth;
      lightboxImage.classList.add(direction > 0 ? 'slide-next' : 'slide-prev');
    }
    if (lightboxCount) lightboxCount.textContent = `${activeCertificate + 1} / ${certificateButtons.length}`;
  };

  const openLightbox = index => {
    showCertificate(index);
    previousFocus = pageOpenDialog(lightbox, closeButton || lightbox.querySelector('button') || lightbox);
  };

  const closeLightbox = () => pageCloseDialog(lightbox, previousFocus);

  certificateButtons.forEach((button, index) => {
    button.addEventListener('click', event => {
      event.preventDefault();
      openLightbox(index);
    });
  });

  closeButton?.addEventListener('click', closeLightbox);
  previousButton?.addEventListener('click', () => showCertificate(activeCertificate - 1, -1));
  nextButton?.addEventListener('click', () => showCertificate(activeCertificate + 1, 1));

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

  pageBindDialogKeys(lightbox, closeLightbox, event => {
    if (event.key === 'ArrowLeft') showCertificate(activeCertificate - 1, -1);
    if (event.key === 'ArrowRight') showCertificate(activeCertificate + 1, 1);
  });
}

});

runPageFeature('about-video', () => {
// About video lightbox
const videoTriggers = document.querySelectorAll('.video-play, .profile-team-video[data-video-src], .profile-land-note button[data-video-src]');
let videoLightbox = document.querySelector('.video-popup:not(.events-video)');
if (videoLightbox && !videoLightbox.querySelector('video')) {
  videoLightbox.remove();
  videoLightbox = null;
}

if (!videoLightbox && videoTriggers.length) {
  const sourceUrl = videoTriggers[0].dataset.videoSrc || '';
  if (sourceUrl) {
    const template = document.createElement('template');
    template.innerHTML = `<div class="lightbox video-popup"><button type="button"><svg viewBox="0 0 24 24"><path d="M18 6 6 18M6 6l12 12"></path></svg></button><video controls="" playsinline="" preload="none"><source src="" type="video/mp4"></video></div>`;
    videoLightbox = template.content.firstElementChild;
    videoLightbox.querySelector('source').src = sourceUrl;
    document.body.append(videoLightbox);
  }
}

const video = videoLightbox?.querySelector('video');
const closeVideoButton = videoLightbox?.querySelector(':scope > button:first-child');

if (videoTriggers.length && video && closeVideoButton) {
  let videoPreviousFocus = null;

  const closeVideo = () => {
    pageResetVideo(video);
    pageCloseDialog(videoLightbox, videoPreviousFocus);
  };

  videoTriggers.forEach(videoTrigger => videoTrigger.addEventListener('click', event => {
    event.preventDefault();
    const source = video.querySelector('source');
    const sourceUrl = videoTrigger.dataset.videoSrc || '';
    if (!source || !sourceUrl) return;
    if (source.getAttribute('src') !== sourceUrl) {
      source.src = sourceUrl;
      video.load();
    }
    videoPreviousFocus = pageOpenDialog(videoLightbox, closeVideoButton);
    video.muted = false;
    video.volume = 1;
    pagePlayVideo(video);
  }));

  closeVideoButton.addEventListener('click', closeVideo);
  pageBindBackdropClose(videoLightbox, closeVideo);

  pageBindDialogKeys(videoLightbox, closeVideo);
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
  const groupedSlides = [...slider.querySelectorAll('[data-slider-slides] [data-slide-item]')];
  const slides = groupedSlides.length ? groupedSlides : [...slider.querySelectorAll('[data-slider-slides] img')];
  const dotsContainer = slider.querySelector('[data-slider-dots]');
  if (slides.length < 1 || !dotsContainer) return;

  const dots = slides.map((slide, i) => {
    const dot = document.createElement('button');
    dot.type = 'button';
    dot.className = 'slider-dot';
    dot.dataset.slideIndex = String(i);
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

});

runPageFeature('exhibition-video', () => {
// Exhibition video gallery
let eventVideoPopup = document.querySelector('.events-video');
const eventVideoSourceTriggers = [...document.querySelectorAll('.events-list article [data-video-src], .events-list [data-video-index][data-video-src]')];
if (eventVideoPopup && !eventVideoPopup.querySelector('.video-list video') && eventVideoSourceTriggers.length) {
  eventVideoPopup.remove();
  eventVideoPopup = null;
}

if (!eventVideoPopup && eventVideoSourceTriggers.length) {
  const template = document.createElement('template');
  template.innerHTML = `<div class="lightbox video-popup events-video">
  <button type="button"><svg viewBox="0 0 24 24"><path d="M18 6 6 18M6 6l12 12"></path></svg></button>
  <button class="video-prev" type="button"><svg viewBox="0 0 24 24"><path d="m15 18-6-6 6-6"></path></svg></button>
  <div class="video-list"><span class="video-date"></span></div>
  <button class="video-next" type="button"><svg viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"></path></svg></button>
</div>`;
  eventVideoPopup = template.content.firstElementChild;
  const list = eventVideoPopup.querySelector('.video-list');
  const date = list.querySelector('.video-date');
  eventVideoSourceTriggers.forEach((trigger, index) => {
    const player = document.createElement('video');
    player.setAttribute('controls', '');
    player.setAttribute('playsinline', '');
    player.setAttribute('preload', 'none');
    if (index === 0) player.classList.add('is-active');
    const source = document.createElement('source');
    source.src = trigger.dataset.videoSrc;
    source.type = 'video/mp4';
    player.append(source);
    list.insertBefore(player, date);
  });
  date.textContent = eventVideoSourceTriggers[0]?.closest('article')?.querySelector('small')?.textContent?.trim() || '';
  document.body.append(eventVideoPopup);
}

if (eventVideoPopup && eventVideoSourceTriggers.length) {
  const videoList = eventVideoPopup.querySelector('.video-list');
  const currentVideos = [...(videoList?.querySelectorAll('video') ?? [])];
  if (videoList && currentVideos.length !== eventVideoSourceTriggers.length) {
    currentVideos.forEach(video => video.remove());
    const date = videoList.querySelector('.video-date');
    eventVideoSourceTriggers.forEach((trigger, index) => {
      const player = document.createElement('video');
      player.controls = true;
      player.playsInline = true;
      player.preload = 'none';
      if (index === 0) player.classList.add('is-active');
      const source = document.createElement('source');
      source.src = trigger.dataset.videoSrc;
      source.type = 'video/mp4';
      player.append(source);
      videoList.insertBefore(player, date || null);
    });
  } else if (videoList) {
    currentVideos.forEach((player, index) => {
      const trigger = eventVideoSourceTriggers[index];
      if (!trigger) return;
      let source = player.querySelector('source');
      if (!source) {
        source = document.createElement('source');
        player.append(source);
      }
      player.removeAttribute('src');
      source.src = trigger.dataset.videoSrc;
      source.type = 'video/mp4';
      player.classList.toggle('is-active', index === 0);
      player.load();
    });
  }
}
const eventVideos = [...(eventVideoPopup?.querySelectorAll('.video-list video') ?? [])];
const eventVideoClose = eventVideoPopup?.querySelector(':scope > button:first-child');
const eventVideoPrev = eventVideoPopup?.querySelector('.video-prev');
const eventVideoNext = eventVideoPopup?.querySelector('.video-next');

if (eventVideos.length && eventVideoClose && eventVideoPrev && eventVideoNext) {
  const eventVideoTriggers = document.querySelectorAll('.events-list article [data-video-src], .events-list [data-video-index][data-video-src]');
  let eventVideoPreviousFocus = null;
  let activeEventVideo = 0;

  const eventVideoDate = eventVideoPopup.querySelector('.video-date');

  const showEventVideo = index => {
    const requestedIndex = Number(index);
    activeEventVideo = Number.isInteger(requestedIndex)
      ? ((requestedIndex % eventVideos.length) + eventVideos.length) % eventVideos.length
      : 0;
    const activeTriggerDate = eventVideoTriggers[activeEventVideo]?.closest('article')?.querySelector('small')?.textContent?.trim() || eventVideoTriggers[activeEventVideo]?.querySelector('small')?.textContent?.trim();
    if (eventVideoDate && activeTriggerDate) eventVideoDate.textContent = activeTriggerDate;
    eventVideos.forEach((video, i) => {
      if (i === activeEventVideo) {
        video.classList.add('is-active');
      } else {
        pageResetVideo(video);
        video.classList.remove('is-active');
      }
    });
    const activeVideo = eventVideos[activeEventVideo];
    pagePlayVideo(activeVideo);
  };

  const closeEventVideo = () => {
    eventVideos.forEach(pageResetVideo);
    pageCloseDialog(eventVideoPopup, eventVideoPreviousFocus);
  };

  eventVideoTriggers.forEach((trigger, index) => trigger.addEventListener('click', event => {
    event.preventDefault();
    eventVideoPreviousFocus = pageOpenDialog(eventVideoPopup, eventVideoClose);
    showEventVideo(Number(trigger.dataset.videoIndex ?? index));
  }));

  eventVideoPrev.addEventListener('click', () => showEventVideo(activeEventVideo - 1));
  eventVideoNext.addEventListener('click', () => showEventVideo(activeEventVideo + 1));
  eventVideoClose.addEventListener('click', closeEventVideo);
  pageBindBackdropClose(eventVideoPopup, closeEventVideo);
  pageBindDialogKeys(eventVideoPopup, closeEventVideo, event => {
    if (event.key === 'ArrowLeft') showEventVideo(activeEventVideo - 1);
    if (event.key === 'ArrowRight') showEventVideo(activeEventVideo + 1);
  });
}

});

/* Element library interactions */
(() => {
  try {
  const getModalVideo = modal => modal.querySelector('video');
  let modalPreviousFocus = null;

  const closeModal = modal => {
    if (!modal) return;
    pageCloseDialog(modal, modalPreviousFocus);
    modalPreviousFocus = null;
    const video = getModalVideo(modal);
    if (video) pageResetVideo(video);
  };

  const openModal = modal => {
    modalPreviousFocus = pageOpenDialog(modal, modal.querySelector('.lightbox-close'));
    const video = getModalVideo(modal);
    if (video) pagePlayVideo(video);
  };

  document.querySelectorAll('.video-lightbox, .lightbox:not(.video-popup):not(.events-video):not(.certificate-lightbox)').forEach(modal => {
    pageBindDialogKeys(modal, () => closeModal(modal));
    pageBindBackdropClose(modal, () => closeModal(modal));
  });

  document.addEventListener('click', event => {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) return;

    const opener = target.closest('[data-open]');
    if (opener) {
      const modalTarget = opener.dataset.open.trim();
      let modal = document.getElementById(modalTarget)
        || document.getElementsByClassName(modalTarget.startsWith('.') ? modalTarget.slice(1) : modalTarget)[0]
        || null;
      if (!modal) {
        try { modal = document.querySelector(modalTarget); } catch (_) {}
      }
      if (modal && modal.matches('.video-lightbox, .lightbox, .video-popup, .certificate-lightbox, .events-video')) {
        event.preventDefault();
        openModal(modal);
      }
      return;
    }

    const closer = target.closest('.lightbox-close');
    if (closer) {
      closeModal(closer.closest('.video-lightbox, .lightbox, .video-popup, .certificate-lightbox, .events-video'));
      return;
    }

  });

  } catch (error) {
    console.error('[page-interactions] element-library failed:', error);
  }
})();

document.documentElement.dataset.pageInteractionsReady = '1';

})();
