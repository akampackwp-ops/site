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

/* 4.html */
(()=>{
(()=>{const root=document.querySelector('.p87-hero');if(!root)return;const copies=[...root.querySelectorAll('[data-copy]')],visuals=[...root.querySelectorAll('[data-visual]')];if(!copies.length||copies.length!==visuals.length)return;let n=0,timer=null;const reduced=window.matchMedia&&matchMedia('(prefers-reduced-motion: reduce)').matches;function show(v){n=(v+copies.length)%copies.length;copies.forEach((x,i)=>x.classList.toggle('active',i===n));visuals.forEach((x,i)=>x.classList.toggle('active',i===n));const count=root.querySelector('[data-count]'),bar=root.querySelector('[data-progress]');if(count)count.textContent=String(n+1).padStart(2,'0')+' / '+String(copies.length).padStart(2,'0');if(bar){bar.style.width='0%';requestAnimationFrame(()=>{bar.style.width='100%'})}}function stop(){if(timer){clearInterval(timer);timer=null}}function start(){stop();if(!reduced&&!document.hidden)timer=setInterval(()=>show(n+1),7200)}const prev=root.querySelector('[data-prev]'),next=root.querySelector('[data-next]'),toggle=root.querySelector('[data-toggle]');if(prev)prev.addEventListener('click',()=>{show(n-1);start()});if(next)next.addEventListener('click',()=>{show(n+1);start()});if(toggle)toggle.addEventListener('click',()=>{const paused=toggle.dataset.paused!=='true';toggle.dataset.paused=String(paused);toggle.textContent=paused?'▶':'Ⅱ';toggle.setAttribute('aria-label',paused?'ادامه پخش خودکار':'توقف پخش خودکار');paused?stop():start()});root.addEventListener('pointerenter',stop);root.addEventListener('pointerleave',start);root.addEventListener('focusin',stop);root.addEventListener('focusout',start);document.addEventListener('visibilitychange',start);show(0);start()})();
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
