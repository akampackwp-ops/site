(() => {
  const getModalVideo = modal => modal.querySelector('video');

  const closeModal = modal => {
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
    const video = getModalVideo(modal);
    if (!video) return;
    video.pause();
    try { video.currentTime = 0; } catch (_) {}
  };

  const openModal = modal => {
    if (!modal) return;
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    const video = getModalVideo(modal);
    if (!video) return;
    const playback = video.play();
    if (playback && typeof playback.catch === 'function') playback.catch(() => {});
  };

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

    const backdrop = target.closest('.video-lightbox');
    if (backdrop && target === backdrop) closeModal(backdrop);
  });

  document.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    document.querySelectorAll('.video-lightbox.is-open')
      .forEach(closeModal);
  });

  const button = document.getElementById('menuToggle');
  const nav = document.getElementById('mainNav');

  if (button && nav) {
    const setMenuState = opened => {
      nav.classList.toggle('open', opened);
      button.setAttribute('aria-expanded', String(opened));
      button.textContent = opened ? '×' : '☰';
    };

    button.addEventListener('click', () => {
      setMenuState(!nav.classList.contains('open'));
    });

    nav.querySelectorAll('a').forEach(link => {
      link.addEventListener('click', () => setMenuState(false));
    });
  }

  const items = document.querySelectorAll('.reveal');
  if (!items.length) return;

  if ('IntersectionObserver' in window && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    const observer = new IntersectionObserver(entries => {
      entries.forEach(entry => {
        if (!entry.isIntersecting) return;
        const item = entry.target;
        item.classList.add('visible');
        observer.unobserve(item);
      });
    }, { threshold: 0.12 });

    items.forEach(item => observer.observe(item));
  } else {
    items.forEach(item => item.classList.add('visible'));
  }
})();
