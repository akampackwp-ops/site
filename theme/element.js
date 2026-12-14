(() => {
  const closeModal = modal => {
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
    const video = modal.querySelector('video');
    if (video) {
      video.pause();
      try { video.currentTime = 0; } catch (_) {}
    }
  };

  const openModal = modal => {
    if (!modal) return;
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    const video = modal.querySelector('video');
    if (video) {
      const playback = video.play();
      if (playback && typeof playback.catch === 'function') playback.catch(() => {});
    }
  };

  document.addEventListener('click', event => {
    const opener = event.target.closest('[data-open]');
    if (opener) {
      const target = document.getElementById(opener.dataset.open);
      if (target) {
        event.preventDefault();
        openModal(target);
      }
      return;
    }

    const closer = event.target.closest('[data-close], .lightbox-close');
    if (closer) {
      closeModal(closer.closest('.ab22-modal, .b19-modal, .ab24-modal, .video-lightbox'));
      return;
    }

    const backdrop = event.target.closest('.ab22-modal, .b19-modal, .ab24-modal, .video-lightbox');
    if (backdrop && event.target === backdrop) closeModal(backdrop);
  });

  document.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    document.querySelectorAll('.ab22-modal.is-open, .b19-modal.is-open, .ab24-modal.is-open, .video-lightbox.is-open')
      .forEach(closeModal);
  });
})();
