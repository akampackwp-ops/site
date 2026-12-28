(() => {
'use strict';

document.documentElement.classList.add('js');

document.addEventListener('click', event => {
  if (!(event.target instanceof Element)) return;
  document.querySelectorAll('details.hem2-language[open]').forEach(menu => {
    if (!menu.contains(event.target)) menu.open = false;
  });
  const option = event.target.closest('.hem2-language-option');
  if (!option || option instanceof HTMLAnchorElement) return;
  const destination = option.dataset.href;
  if (destination) window.location.assign(destination);
});


const toggle = document.querySelector('.public-menu-toggle');
const header = toggle?.closest('.public-header');
const navigation = document.getElementById('public-navigation');

if (toggle && header && navigation) {
  const close = (restoreFocus = false) => {
    header.classList.remove('menu-open');
    toggle.setAttribute('aria-expanded', 'false');
    if (restoreFocus) toggle.focus();
  };

  toggle.addEventListener('click', () => {
    const open = toggle.getAttribute('aria-expanded') !== 'true';
    header.classList.toggle('menu-open', open);
    toggle.setAttribute('aria-expanded', String(open));
    if (open) navigation.querySelector('a')?.focus();
  });

  navigation.addEventListener('click', event => {
    if (event.target instanceof Element && event.target.closest('a')) close();
  });

  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') close(true);
  });

  window.addEventListener('resize', () => {
    if (window.innerWidth > 760) close();
  });
}

})();
