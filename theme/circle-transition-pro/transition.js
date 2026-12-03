(() => {
  const params = new URLSearchParams(location.search);
  const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const pointFromParams = () => ({
    x: Math.max(0, Math.min(innerWidth, Number(params.get('x')) || innerWidth / 2)),
    y: Math.max(0, Math.min(innerHeight, Number(params.get('y')) || innerHeight / 2))
  });
  const radiusAt = (p) => Math.hypot(Math.max(p.x, innerWidth - p.x), Math.max(p.y, innerHeight - p.y)) + 36;
  const makeLayer = (className) => {
    const node = document.createElement('div');
    node.className = className;
    document.body.appendChild(node);
    return node;
  };
  const circle = (node, p, radius) => {
    node.style.clipPath = `circle(${radius}px at ${p.x}px ${p.y}px)`;
  };

  if (params.get('enter') === '1' && !reduced) {
    const p = pointFromParams();
    const cover = makeLayer('motion-cover');
    circle(cover, p, radiusAt(p));
    requestAnimationFrame(() => requestAnimationFrame(() => {
      cover.animate(
        [{ clipPath: `circle(${radiusAt(p)}px at ${p.x}px ${p.y}px)` }, { clipPath: `circle(0px at ${p.x}px ${p.y}px)` }],
        { duration: 1050, easing: 'cubic-bezier(.76,0,.18,1)', fill: 'forwards' }
      ).onfinish = () => cover.remove();
    }));
    history.replaceState(null, '', location.pathname);
  }

  document.addEventListener('click', (event) => {
    const link = event.target.closest('a[href]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.target || link.hasAttribute('download')) return;
    const url = new URL(link.href, location.href);
    if (url.origin !== location.origin || !/^https?:$/.test(url.protocol) || url.pathname === location.pathname && !url.search) return;
    event.preventDefault();
    if (reduced) { location.href = url.href; return; }

    const p = { x: event.clientX, y: event.clientY };
    const destination = document.body.classList.contains('stage') ? 'index.html' : 'stage.html';
    const target = new URL(destination, location.href);
    target.searchParams.set('enter', '1');
    target.searchParams.set('x', Math.round(p.x));
    target.searchParams.set('y', Math.round(p.y));

    link.classList.remove('transition-flash');
    void link.offsetWidth;
    link.classList.add('transition-flash');

    const ring = makeLayer('motion-ring');
    const max = radiusAt(p);
    ring.style.left = `${p.x - max}px`;
    ring.style.top = `${p.y - max}px`;
    ring.style.width = `${max * 2}px`;
    ring.style.height = `${max * 2}px`;
    ring.style.borderRadius = '50%';
    ring.style.background = 'radial-gradient(circle, transparent 0 55%, #fff 56% 61%, transparent 62%)';
    ring.animate(
      [{ transform: 'scale(1)', opacity: 1 }, { transform: 'scale(.018)', opacity: 1 }],
      { duration: 560, delay: 500, easing: 'cubic-bezier(.7,0,.2,1)', fill: 'forwards' }
    ).onfinish = () => {
      ring.remove();
      const cover = makeLayer('motion-cover');
      circle(cover, p, 0);
      cover.animate(
        [{ clipPath: `circle(0px at ${p.x}px ${p.y}px)` }, { clipPath: `circle(${max}px at ${p.x}px ${p.y}px)` }],
        { duration: 780, easing: 'cubic-bezier(.76,0,.18,1)', fill: 'forwards' }
      ).onfinish = () => { location.href = target.href; };
    };
  });
})();
