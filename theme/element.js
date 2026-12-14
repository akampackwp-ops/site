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


/* Interactive behaviors imported from the added standalone page concepts. */

/* 18.html */
(()=>{
(()=>{const rail=document.getElementById('p77-slider');if(!rail)return;const slides=[...rail.querySelectorAll('.p77-slide')];let i=0;function go(n){i=(n+slides.length)%slides.length;slides.forEach((s,j)=>s.classList.toggle('active',j===i));rail.scrollTo({left:slides[i].offsetLeft,behavior:'smooth'});document.getElementById('p77-num').textContent=String(i+1).padStart(2,'0');document.getElementById('p77-progress').style.width=((i+1)/slides.length*100)+'%'}document.getElementById('p77-next').addEventListener('click',()=>go(i+1));document.getElementById('p77-prev').addEventListener('click',()=>go(i-1));rail.addEventListener('keydown',e=>{if(e.key==='ArrowLeft')go(i+1);if(e.key==='ArrowRight')go(i-1)})})();
})();

/* 24.html */
(()=>{
const observer = new IntersectionObserver(entries => entries.forEach(entry => { if(entry.isIntersecting){entry.target.classList.add('visible');observer.unobserve(entry.target)} }), {threshold:.12});
    document.querySelectorAll('.reveal').forEach(el=>observer.observe(el));
    const menu=document.querySelector('.menu');document.querySelectorAll('.menu a').forEach(a=>a.addEventListener('click',()=>menu.classList.remove('show')));
})();

/* 3.html */
(()=>{
(()=>{const r=document.querySelector('.p81-hero');if(!r)return;const s=[{img:'img/22.webp',alt:'نمای نزدیک رول و محور دستگاه تولید فیلم',label:'01 / PROCESS DETAIL',title:'مهندسیِ فیلم،<br><em>از ساختار تا عملکرد</em>',copy:'عملکرد فیلم از انتخاب مواد و ساختار آن آغاز می‌شود و در فرایند بسته‌بندی، نگهداری و حمل‌ونقل معنا پیدا می‌کند. هر کاربرد، ویژگی‌های متناسب خود را می‌طلبد.'},{img:'img/21.webp',alt:'رول‌های فیلم شفاف در تصویر استودیویی محصول',label:'02 / MATERIAL IN FOCUS',title:'ساختار و کاربرد،<br><em>در یک مسیر هماهنگ</em>',copy:'فیلم باید با نوع بار، روش بسته‌بندی و شرایط استفاده هماهنگ باشد. انتخاب درست از تعریف نیاز آغاز می‌شود.'},{img:'img/24.webp',alt:'نمای خط تولید و تعداد زیادی رول فیلم در پیش‌زمینه',label:'03 / PRODUCTION CONTEXT',title:'از خط تولید،<br><em>تا نیاز واقعی صنعت</em>',copy:'بهینه‌سازی ضخامت و مصرف فیلم زمانی معنا دارد که عملکرد موردنیاز در آزمون و شرایط واقعی حفظ شود.'}];let n=0;const im=r.querySelector('[data-hero-image]'),ti=r.querySelector('[data-title]'),co=r.querySelector('[data-copy]'),la=r.querySelector('[data-label]'),nu=r.querySelector('[data-number]'),ct=r.querySelector('[data-side-count]'),tr=r.querySelector('[data-track]'),ds=[...r.querySelectorAll('[data-dot]')];function show(v){n=(v+s.length)%s.length;const x=s[n];im.src=x.img;im.alt=x.alt;ti.innerHTML=x.title;co.textContent=x.copy;la.textContent=x.label;nu.textContent=String(n+1).padStart(2,'0');ct.textContent=String(n+1).padStart(2,'0')+'—03';tr.style.height=((n+1)/s.length*100)+'%';ds.forEach((d,i)=>{d.classList.toggle('active',i===n);d.setAttribute('aria-pressed',String(i===n))})}r.querySelector('[data-prev]').addEventListener('click',()=>show(n-1));r.querySelector('[data-next]').addEventListener('click',()=>show(n+1));ds.forEach(d=>d.addEventListener('click',()=>show(Number(d.dataset.dot))));show(0)})();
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
