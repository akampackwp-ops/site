const menuToggle = document.querySelector('.menu-toggle');
const primaryNav = document.querySelector('#primary-nav');
const navBackdrop = document.querySelector('.nav-backdrop');
const navClose = document.querySelector('.nav-close');
const siteHeader = document.querySelector('.header');

const trapFocus = (container, event) => {
  if (event.key !== 'Tab') return;
  const focusable = [...container.querySelectorAll('a[href], button:not([disabled]), video[controls], [tabindex]:not([tabindex="-1"])')]
    .filter(element => element.getClientRects().length > 0);
  if (!focusable.length) {
    event.preventDefault();
    return;
  }
  const first = focusable[0];
  const last = focusable[focusable.length - 1];
  if (event.shiftKey && (document.activeElement === first || !container.contains(document.activeElement))) {
    event.preventDefault();
    last.focus();
  } else if (!event.shiftKey && (document.activeElement === last || !container.contains(document.activeElement))) {
    event.preventDefault();
    first.focus();
  }
};

if (menuToggle && primaryNav && siteHeader) {
  const closeMenu = (restoreFocus = false) => {
    primaryNav.classList.remove('is-open');
    siteHeader.classList.remove('menu-open');
    document.body.classList.remove('menu-open');
    menuToggle.setAttribute('aria-expanded', 'false');
    menuToggle.setAttribute('aria-label', 'باز کردن منو');
    if (restoreFocus) menuToggle.focus();
  };

  const openMenu = () => {
    primaryNav.classList.add('is-open');
    siteHeader.classList.add('menu-open');
    document.body.classList.add('menu-open');
    menuToggle.setAttribute('aria-expanded', 'true');
    menuToggle.setAttribute('aria-label', 'بستن منو');
    primaryNav.querySelector('a')?.focus();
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

  document.addEventListener('keydown', event => {
    if (menuToggle.getAttribute('aria-expanded') === 'true' && event.key === 'Tab') {
      trapFocus(primaryNav, event);
      return;
    }
    if (event.key === 'Escape' && menuToggle.getAttribute('aria-expanded') === 'true') {
      closeMenu(true);
    }
  });

  window.addEventListener('resize', () => {
    if (window.innerWidth > 1000) closeMenu();
  });
}

const items = document.querySelectorAll('.hero-content, .feature-list > article, .product-grid, .process-card, .process-photos figure, .market-grid, .industry-grid > div, .about-layout > div, .events-layout, .all-heading, .brand-grid, .cert-head, .cert-grid');
if ('IntersectionObserver' in window) {
  const observer = new IntersectionObserver(entries => {
    entries.forEach(entry => {
      if (entry.isIntersecting) {
        entry.target.classList.add('visible');
        observer.unobserve(entry.target);
      }
    });
  }, { threshold: 0.12 });
  items.forEach(item => {
    item.classList.add('reveal');
    observer.observe(item);
  });
} else {
  items.forEach(item => item.classList.add('visible'));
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
    activeCertificate = (index + certificateButtons.length) % certificateButtons.length;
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
    previousFocus = document.activeElement;
    showCertificate(index);
    lightbox.classList.add('is-open');
    lightbox.setAttribute('aria-hidden', 'false');
    document.body.classList.add('lightbox-open');
    closeButton.focus();
  };

  const closeLightbox = () => {
    lightbox.classList.remove('is-open');
    lightbox.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('lightbox-open');
    if (previousFocus) previousFocus.focus();
  };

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

  document.addEventListener('keydown', event => {
    if (!lightbox.classList.contains('is-open')) return;
    if (event.key === 'Tab') {
      trapFocus(lightbox, event);
      return;
    }
    if (event.key === 'Escape') closeLightbox();
    if (event.key === 'ArrowLeft') showCertificate(activeCertificate - 1, -1);
    if (event.key === 'ArrowRight') showCertificate(activeCertificate + 1, 1);
  });
}


// About video lightbox
const videoTrigger = document.querySelector('.video-play');
const videoLightbox = document.querySelector('#about-video');

if (videoTrigger && videoLightbox &&
    videoLightbox.querySelector('video') &&
    videoLightbox.querySelector(':scope > button:first-child')) {
  const video = videoLightbox.querySelector('video');
  const closeVideoButton = videoLightbox.querySelector(':scope > button:first-child');
  let videoPreviousFocus = null;

  const closeVideo = () => {
    video.pause();
    video.currentTime = 0;
    videoLightbox.classList.remove('is-open');
    videoLightbox.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('lightbox-open');
    if (videoPreviousFocus) videoPreviousFocus.focus();
  };

  videoTrigger.addEventListener('click', () => {
    videoPreviousFocus = document.activeElement;
    videoLightbox.classList.add('is-open');
    videoLightbox.setAttribute('aria-hidden', 'false');
    document.body.classList.add('lightbox-open');
    closeVideoButton.focus();
    video.muted = false;
    video.volume = 1;
    const playback = video.play();
    if (playback && typeof playback.catch === 'function') playback.catch(() => {
      video.controls = true;
    });
  });

  closeVideoButton.addEventListener('click', closeVideo);
  videoLightbox.addEventListener('click', event => {
    if (event.target === videoLightbox) closeVideo();
  });

  document.addEventListener('keydown', event => {
    if (!videoLightbox.classList.contains('is-open')) return;
    if (event.key === 'Tab') {
      trapFocus(videoLightbox, event);
      return;
    }
    if (event.key === 'Escape') closeVideo();
  });
}

// Process feature image slider
document.querySelectorAll('[data-process-slider], [data-events-slider]').forEach(slider => {
  const slides = [...slider.querySelectorAll('.process-slides img, .events-slides img')];
  const dotsContainer = slider.querySelector('.process-dots, .events-dots');
  if (slides.length < 1 || !dotsContainer) return;

  const dots = slides.map((slide, i) => {
    const dot = document.createElement('button');
    dot.type = 'button';
    dot.setAttribute('aria-label', 'نمایش تصویر ' + (i + 1));
    dot.addEventListener('click', () => {
      show(i);
      restart();
    });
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

  const section = slider.closest('.process') || slider.closest('.events') || slider;
  let inView = false;
  let isHovered = false;
  let isFocused = false;
  const prefersReducedMotion = window.matchMedia &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  const stop = () => {
    clearInterval(timer);
    timer = null;
  };

  const restart = () => {
    stop();
    if (!inView || isHovered || isFocused || document.hidden || prefersReducedMotion) return;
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
  document.addEventListener('visibilitychange', restart);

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


// Exhibition video gallery
const eventVideoPopup = document.querySelector('#event-video');
if (eventVideoPopup &&
    eventVideoPopup.querySelector('.video-list video') &&
    eventVideoPopup.querySelector(':scope > button:first-child') &&
    eventVideoPopup.querySelector('.video-prev') &&
    eventVideoPopup.querySelector('.video-next')) {
  const eventVideos = [...eventVideoPopup.querySelectorAll('.video-list video')];
  const eventVideoClose = eventVideoPopup.querySelector(':scope > button:first-child');
  const eventVideoPrev = eventVideoPopup.querySelector('.video-prev');
  const eventVideoNext = eventVideoPopup.querySelector('.video-next');
  const eventVideoTriggers = document.querySelectorAll('.events-list article > button');
  let eventVideoPreviousFocus = null;
  let activeEventVideo = 0;

  const eventVideoDate = eventVideoPopup.querySelector('.video-date');

  const showEventVideo = index => {
    const requestedIndex = Number(index);
    activeEventVideo = Number.isFinite(requestedIndex)
      ? ((requestedIndex % eventVideos.length) + eventVideos.length) % eventVideos.length
      : 0;
    const activeTriggerDate = eventVideoTriggers[activeEventVideo]?.querySelector('small')?.textContent?.trim();
    if (eventVideoDate && activeTriggerDate) eventVideoDate.textContent = activeTriggerDate;
    eventVideos.forEach((video, i) => {
      if (i === activeEventVideo) {
        video.classList.add('is-active');
      } else {
        video.pause();
        video.currentTime = 0;
        video.classList.remove('is-active');
      }
    });
    const playback = eventVideos[activeEventVideo].play();
    if (playback && typeof playback.catch === 'function') playback.catch(() => {
      eventVideos[activeEventVideo].controls = true;
    });
  };

  const closeEventVideo = () => {
    eventVideos.forEach(video => {
      video.pause();
      video.currentTime = 0;
    });
    eventVideoPopup.classList.remove('is-open');
    eventVideoPopup.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('lightbox-open');
    if (eventVideoPreviousFocus) eventVideoPreviousFocus.focus();
  };

  eventVideoTriggers.forEach((trigger, index) => trigger.addEventListener('click', () => {
    eventVideoPreviousFocus = document.activeElement;
    eventVideoPopup.classList.add('is-open');
    eventVideoPopup.setAttribute('aria-hidden', 'false');
    document.body.classList.add('lightbox-open');
    eventVideoClose.focus();
    showEventVideo(Number(trigger.dataset.videoIndex ?? index));
  }));

  eventVideoPrev.addEventListener('click', () => showEventVideo(activeEventVideo - 1));
  eventVideoNext.addEventListener('click', () => showEventVideo(activeEventVideo + 1));
  eventVideoClose.addEventListener('click', closeEventVideo);
  eventVideoPopup.addEventListener('click', event => {
    if (event.target === eventVideoPopup) closeEventVideo();
  });
  document.addEventListener('keydown', event => {
    if (!eventVideoPopup.classList.contains('is-open')) return;
    if (event.key === 'Tab') {
      trapFocus(eventVideoPopup, event);
      return;
    }
    if (event.key === 'Escape') closeEventVideo();
    if (event.key === 'ArrowLeft') showEventVideo(activeEventVideo - 1);
    if (event.key === 'ArrowRight') showEventVideo(activeEventVideo + 1);
  });
}
