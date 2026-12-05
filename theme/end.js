const items = document.querySelectorAll('.feature-item, .product-card, .process-feature, .process-gallery figure, .market-grid > div, .industry-card, .events-photo, .events-list article, .brand-grid > div, .certificate-grid figure');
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