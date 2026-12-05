const items = document.querySelectorAll('.hero-content, .feature-item, .product-heading, .product-card, .process-heading, .process-feature, .process-gallery figure, .export-heading, .market-grid > div, .section-head, .industry-card, .about-layout > div, .events-heading, .events-photo, .events-list article, .brands-heading, .brand-grid > div, .certificate-heading, .certificate-grid figure');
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
