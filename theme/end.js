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


// Process feature image slider
document.querySelectorAll('[data-process-slider]').forEach(slider => {
  const slides = [...slider.querySelectorAll('.process-feature-slides img')];
  const dots = [...slider.querySelectorAll('.process-feature-dots button')];
  if (slides.length < 2) return;
  let active = Math.max(0, slides.findIndex(slide => slide.classList.contains('is-active')));
  let timer;

  const show = index => {
    active = (index + slides.length) % slides.length;
    slides.forEach((slide, i) => slide.classList.toggle('is-active', i === active));
    dots.forEach((dot, i) => dot.classList.toggle('is-active', i === active));
  };
  const restart = () => {
    clearInterval(timer);
    timer = setInterval(() => show(active + 1), 5000);
  };
  dots.forEach((dot, i) => dot.addEventListener('click', () => {
    show(i);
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
  show(active);
  restart();
});


// End3 process gallery: independent, staggered image crossfades
document.querySelectorAll('.page-end3 .process-gallery').forEach(gallery => {
  const images = [...gallery.querySelectorAll('figure img')];
  const imagePool = ["12.webp","ceo/ceo1.webp","ceo/ceo2.webp","ceo/ceo3.webp","ceo/ceo4.webp","ceo/ceo5.webp","ceo/ceo6.webp","ceo/ceo7.webp","ceo/ceo8.webp","ceo/ceo9.webp","ceo/ceo10.webp","ceo/ceo11.webp","ceo/ceo12.webp","ceo/ceo13.webp","ceo/ceo14.webp","ceo/ceo15.webp","ceo/ceo16.webp","ceo/ceo17.webp","ceo/ceo19.webp","ceo/ceo20.webp","ceo/ceo22.webp","ceo/ceo24.webp","ceo/ceo25.webp","ceo/ceo26.webp","ceo/ceo27.webp","ceo/ceo28.webp","ceo/ceo29.webp","ceo/ceo30.webp","ceo/ceo31.webp","ceo/ceo32.webp","ceo/ceo33.webp","ceo/ceo34.webp","ceo/ceo35.webp","ceo/ceo36.webp","ceo/ceo37.webp","ceo/ceo38.webp","ceo/ceo39.webp","ceo/ceo40.webp","ceo/ceo41.webp","ceo/ceo42.webp","ceo/ceo43.webp","ceo/ceo44.webp","ceo/ceo45.webp","ceo/ceo46.webp","ceo/ceo47.webp","ceo/ceo48.webp","ceo/ceo49.webp","ceo/ceo50.webp","ceo/ceo51.webp","ceo/ceo52.webp","ceo/ceo53.webp","ceo/ceo54.webp","ceo/ceo55.webp","ceo/ceo56.webp","ceo/ceo57.webp","ceo/ceo58.webp","ceo/ceo59.webp","ceo/ceo60.webp"].map(path => 'img/' + path);
  if (!images.length || imagePool.length <= images.length) return;

  const schedule = image => {
    const delay = 2200 + Math.random() * 4200;
    setTimeout(() => changeImage(image), delay);
  };

  const changeImage = image => {
    const current = image.getAttribute('src');
    const used = images
      .filter(other => other !== image)
      .map(other => other.getAttribute('src'));
    const choices = imagePool.filter(path => path !== current && !used.includes(path));
    const next = choices[Math.floor(Math.random() * choices.length)];
    if (!next) return schedule(image);

    const preload = new Image();
    preload.onload = () => {
      image.classList.add('is-fading');
      setTimeout(() => {
        image.src = next;
        image.classList.remove('is-fading');
        schedule(image);
      }, 750);
    };
    preload.onerror = () => schedule(image);
    preload.src = next;
  };

  images.forEach((image, index) => {
    setTimeout(() => schedule(image), 700 + index * (550 + Math.random() * 850));
  });
});
