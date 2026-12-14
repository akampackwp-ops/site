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
      closeModal(closer.closest('.video-lightbox'));
      return;
    }

    const backdrop = event.target.closest('.video-lightbox');
    if (backdrop && event.target === backdrop) closeModal(backdrop);
  });

  document.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    document.querySelectorAll('.video-lightbox.is-open')
      .forEach(closeModal);
  });
})();


/* Interactive behaviors imported from the added standalone page concepts. */

/* 24.html */
(()=>{
const observer = new IntersectionObserver(entries => entries.forEach(entry => { if(entry.isIntersecting){entry.target.classList.add('visible');observer.unobserve(entry.target)} }), {threshold:.12});
    document.querySelectorAll('.reveal').forEach(el=>observer.observe(el));
    const menu=document.querySelector('.menu');document.querySelectorAll('.menu a').forEach(a=>a.addEventListener('click',()=>menu.classList.remove('show')));
})();

/* 5.html */
(()=>{
(()=>{
 const button=document.getElementById('menuToggle'),nav=document.getElementById('mainNav');
 button.addEventListener('click',()=>{const opened=nav.classList.toggle('open');button.setAttribute('aria-expanded',String(opened));button.textContent=opened?'×':'☰'});
 nav.querySelectorAll('a').forEach(link=>link.addEventListener('click',()=>{nav.classList.remove('open');button.setAttribute('aria-expanded','false');button.textContent='☰'}));
 const items=document.querySelectorAll('.reveal');
 if('IntersectionObserver'in window&&!window.matchMedia('(prefers-reduced-motion: reduce)').matches){
  const io=new IntersectionObserver(entries=>entries.forEach(entry=>{if(entry.isIntersecting){entry.target.classList.add('visible');io.unobserve(entry.target)}}),{threshold:.12});
  items.forEach(item=>io.observe(item));
 }else items.forEach(item=>item.classList.add('visible'));
})();
})();
