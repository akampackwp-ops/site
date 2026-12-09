/* Product page navigation */
(() => {
 const header = document.querySelector('.header');
 const toggle = document.querySelector('.menu-toggle');
 const nav = document.querySelector('#primary-nav');
 const close = document.querySelector('.nav-close');
 const backdrop = document.querySelector('.nav-backdrop');
 if (!header || !toggle || !nav) return;
 const setOpen = open => {
  nav.classList.toggle('is-open', open);
  header.classList.toggle('menu-open', open);
  document.body.classList.toggle('menu-open', open);
  toggle.setAttribute('aria-expanded', String(open));
  toggle.setAttribute('aria-label', open ? 'بستن منو' : 'باز کردن منو');
  if (open) nav.querySelector('a')?.focus();
  else toggle.focus();
 };
 toggle.addEventListener('click', () => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
 close?.addEventListener('click', () => setOpen(false));
 backdrop?.addEventListener('click', () => setOpen(false));
 nav.querySelectorAll('a').forEach(link => link.addEventListener('click', () => {
  nav.classList.remove('is-open');
  header.classList.remove('menu-open');
  document.body.classList.remove('menu-open');
  toggle.setAttribute('aria-expanded','false');
 }));
 document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') setOpen(false);
 });
 window.addEventListener('resize', () => {
  if (window.innerWidth > 1000 && toggle.getAttribute('aria-expanded') === 'true') setOpen(false);
 });
})();
