(() => {
  const content = document.querySelector('#page-content');
  if (!content) return;

  let activeRequest = null;
  let navigating = false;

  const isInternalPage = (url) =>
    url.origin === location.origin &&
    /^https?:$/.test(url.protocol) &&
    !url.hash.startsWith('#!');

  const updatePage = (html, url, addHistory) => {
    const nextDocument = new DOMParser().parseFromString(html, 'text/html');
    const nextContent = nextDocument.querySelector('#page-content');
    if (!nextContent) throw new Error('Missing #page-content in destination');

    document.body.className = nextDocument.body.className;
    content.replaceWith(nextContent);
    document.querySelector('#page-content').id = 'page-content';

    const nextTitle = nextDocument.querySelector('title');
    if (nextTitle) document.title = nextTitle.textContent;

    const nextTheme = nextDocument.querySelector('meta[name="theme-color"]');
    const currentTheme = document.querySelector('meta[name="theme-color"]');
    if (nextTheme && currentTheme) currentTheme.content = nextTheme.content;

    const destinationLink = document.body.classList.contains('stage') ? 'index.html' : 'stage.html';
    const headerLink = document.querySelector('.topbar [data-page-link]');
    if (headerLink) {
      headerLink.href = destinationLink;
      headerLink.innerHTML = document.body.classList.contains('stage')
        ? 'بازگشت به صفحه اول <b>←</b>'
        : 'مشاهده صفحه دوم <b>←</b>';
    }

    if (addHistory) history.pushState({ ajaxPage: true }, '', url.href);
    window.scrollTo({ top: 0, behavior: 'instant' });
  };

  const navigate = async (url, addHistory = true) => {
    if (navigating) return;
    navigating = true;
    if (activeRequest) activeRequest.abort();
    activeRequest = new AbortController();
    document.body.classList.add('is-loading');

    try {
      const response = await fetch(url.href, {
        signal: activeRequest.signal,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      });
      if (!response.ok) throw new Error('Page request failed: ' + response.status);
      const html = await response.text();
      updatePage(html, url, addHistory);
    } catch (error) {
      if (error.name !== 'AbortError') location.href = url.href;
    } finally {
      document.body.classList.remove('is-loading');
      activeRequest = null;
      navigating = false;
    }
  };

  document.addEventListener('click', (event) => {
    const link = event.target.closest('a[href]');
    if (!link || event.defaultPrevented || event.button !== 0 ||
        event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ||
        link.target || link.hasAttribute('download')) return;

    const url = new URL(link.href, location.href);
    if (!isInternalPage(url)) return;
    if (url.pathname === location.pathname && url.search === location.search) return;

    event.preventDefault();
    navigate(url, true);
  });

  window.addEventListener('popstate', () => {
    navigate(new URL(location.href), false);
  });
})();