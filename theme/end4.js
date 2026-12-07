const items = document.querySelectorAll('.hero-content, .feature-item, .product-heading, .product-grid, .process-heading, .process-feature, .process-gallery figure, .export-heading, .market-grid, .section-head, .industry-card, .about-layout > div, .events-heading, .events-layout, .brands-heading, .brand-grid, .certificate-heading, .certificate-grid');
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


const certificateButtons = [...document.querySelectorAll('.certificate-open')];
const lightbox = document.querySelector('#certificate-lightbox');

if (lightbox && certificateButtons.length) {
  const lightboxImage = lightbox.querySelector('.lightbox-content img');
  const lightboxContent = lightbox.querySelector('.lightbox-content');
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
    if (event.target !== lightboxImage || event.button > 0) return;
    dragStartX = event.clientX;
    dragPointerId = event.pointerId;
    lightboxContent.setPointerCapture(event.pointerId);
  });

  lightboxContent.addEventListener('pointerup', event => {
    if (dragStartX === null || event.pointerId !== dragPointerId) return;
    const distance = event.clientX - dragStartX;
    dragStartX = null;
    dragPointerId = null;
    lightboxContent.classList.remove('is-dragging');
    if (Math.abs(distance) < 55) return;
    dragged = true;
    if (distance < 0) showCertificate(activeCertificate + 1, 1);
    else showCertificate(activeCertificate - 1, -1);
  });

  lightboxContent.addEventListener('pointercancel', () => {
    dragStartX = null;
    dragPointerId = null;
    lightboxContent.classList.remove('is-dragging');
  });

  lightboxContent.addEventListener('pointermove', event => {
    if (dragStartX !== null && event.pointerId === dragPointerId) {
      lightboxContent.classList.add('is-dragging');
    }
  });

  lightbox.addEventListener('click', event => {
    if (dragged) {
      dragged = false;
      return;
    }
    if (event.target === lightbox || event.target === lightboxContent) closeLightbox();
  });

  document.addEventListener('keydown', event => {
    if (!lightbox.classList.contains('is-open')) return;
    if (event.key === 'Escape') closeLightbox();
    if (event.key === 'ArrowLeft') showCertificate(activeCertificate - 1, -1);
    if (event.key === 'ArrowRight') showCertificate(activeCertificate + 1, 1);
  });
}


// End4 process image sequence
document.querySelectorAll('[data-process-slider]').forEach(slider => {
  const slides = [...slider.querySelectorAll('.process-feature-slides img')];
  const dots = [...slider.querySelectorAll('.process-feature-dots button')];
  const gallery = document.querySelector('[data-process-thumbs]');
  const thumbs = gallery ? [...gallery.querySelectorAll('img')] : [];
  if (slides.length < 2 || thumbs.length !== 4) return;

  const batchSize = 4;
  let active = Math.max(0, slides.findIndex(slide => slide.classList.contains('is-active')));
  let timer;

  const updateThumbs = batch => {
    const first = batch * batchSize;
    thumbs.forEach((thumb, i) => {
      const source = slides[(first + i) % slides.length];
      thumb.classList.remove('is-changing');
      void thumb.offsetWidth;
      thumb.src = source.getAttribute('src');
      thumb.alt = source.alt;
      thumb.classList.add('is-changing');
      thumb.closest('figure')?.classList.toggle('is-active', first + i === active);
    });
  };

  const show = index => {
    active = (index + slides.length) % slides.length;
    const batch = Math.floor(active / batchSize);
    if (show.currentBatch !== batch) {
      updateThumbs(batch);
      show.currentBatch = batch;
    }
    slides.forEach((slide, i) => slide.classList.toggle('is-active', i === active));
    dots.forEach((dot, i) => dot.classList.toggle('is-active', i === active % batchSize));
    thumbs.forEach((thumb, i) => {
      thumb.closest('figure')?.classList.toggle('is-active', batch * batchSize + i === active);
    });
  };

  const restart = () => {
    clearInterval(timer);
    timer = setInterval(() => show(active + 1), 5000);
  };

  thumbs.forEach((thumb, i) => {
    thumb.closest('figure')?.addEventListener('click', () => {
      const batch = Math.floor(active / batchSize);
      show(batch * batchSize + i);
      restart();
    });
  });

  dots.forEach((dot, i) => dot.addEventListener('click', () => {
    const batch = Math.floor(active / batchSize);
    show(batch * batchSize + i);
    restart();
  }));

  slider.addEventListener('mouseenter', () => clearInterval(timer));
  slider.addEventListener('mouseleave', restart);
  slider.addEventListener('focusin', () => clearInterval(timer));
  slider.addEventListener('focusout', restart);
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) clearInterval(timer);
    else restart();
  });

  show.currentBatch = -1;
  show(active);
  restart();
});
