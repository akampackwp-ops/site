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
  const lightboxCaption = lightbox.querySelector('.lightbox-content figcaption');
  const lightboxCount = lightbox.querySelector('.lightbox-count');
  const closeButton = lightbox.querySelector('.lightbox-close');
  const previousButton = lightbox.querySelector('.lightbox-prev');
  const nextButton = lightbox.querySelector('.lightbox-next');
  let activeCertificate = 0;
  let previousFocus = null;

  const showCertificate = index => {
    activeCertificate = (index + certificateButtons.length) % certificateButtons.length;
    const button = certificateButtons[activeCertificate];
    const image = button.querySelector('img');
    lightboxImage.src = image.src;
    lightboxImage.alt = image.alt;
    lightboxCaption.textContent = button.closest('figure').querySelector('figcaption').textContent;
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
  previousButton.addEventListener('click', () => showCertificate(activeCertificate - 1));
  nextButton.addEventListener('click', () => showCertificate(activeCertificate + 1));

  lightbox.addEventListener('click', event => {
    if (event.target === lightbox) closeLightbox();
  });

  document.addEventListener('keydown', event => {
    if (!lightbox.classList.contains('is-open')) return;
    if (event.key === 'Escape') closeLightbox();
    if (event.key === 'ArrowLeft') showCertificate(activeCertificate - 1);
    if (event.key === 'ArrowRight') showCertificate(activeCertificate + 1);
  });
}
