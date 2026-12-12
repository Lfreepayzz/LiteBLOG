(() => {
  const root = document.documentElement;
  const system = window.matchMedia('(prefers-color-scheme: dark)');
  const storageKey = 'litebbs-default-color-scheme';
  let toggle;
  let mode;
  try { mode = localStorage.getItem(storageKey); } catch { /* Storage is optional. */ }

  const applyMode = () => {
    const dark = mode === 'dark' || (mode !== 'light' && system.matches);
    root.dataset.theme = dark ? 'dark' : 'light';
    toggle?.setAttribute('aria-pressed', String(dark));
  };
  applyMode();
  system.addEventListener('change', applyMode);

  document.addEventListener('DOMContentLoaded', () => {
    toggle = document.getElementById('theme-mode');
    if (toggle) {
      applyMode();
      toggle.hidden = false;
      toggle.addEventListener('click', () => {
        mode = root.dataset.theme === 'dark' ? 'light' : 'dark';
        try { localStorage.setItem(storageKey, mode); } catch { /* Keep the current page usable. */ }
        applyMode();
      });
    }

    const menu = document.getElementById('toggle-menu');
    if (menu) {
      const extensionNavigation = document.getElementById('extension-navigation');
      if (extensionNavigation) {
        const desktopNavigation = extensionNavigation.parentElement;
        const mobileNavigation = menu.querySelector('.nav-popover');
        const narrow = window.matchMedia('(max-width: 768px)');
        const placeNavigation = () => (narrow.matches ? mobileNavigation : desktopNavigation).append(extensionNavigation);
        placeNavigation();
        narrow.addEventListener('change', placeNavigation);
      }
      document.addEventListener('click', (event) => {
        if (menu.open && (!menu.contains(event.target) || event.target.closest('a'))) menu.open = false;
      });
      menu.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && menu.open) {
          menu.open = false;
          menu.querySelector('summary').focus();
        }
      });
    }

    // In-place feed pagination: swap only #recent-posts so the hero banner and
    // sidebar never reload. Progressive enhancement — without fetch/JS the
    // normal pager links still work, and any failure falls back to a full load.
    const feed = document.getElementById('recent-posts');
    if (feed && window.fetch && window.history && window.DOMParser) {
      history.replaceState({ feedPjax: true }, '', location.href);
      const load = async (url, push) => {
        feed.setAttribute('aria-busy', 'true');
        try {
          const res = await fetch(url, { headers: { 'X-Requested-With': 'pjax' }, credentials: 'same-origin' });
          if (!res.ok) throw new Error('pagination failed');
          const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
          const next = doc.getElementById('recent-posts');
          if (!next) { window.location.href = url; return; }
          feed.innerHTML = next.innerHTML;
          if (push) history.pushState({ feedPjax: true }, '', url);
          window.scrollTo({ top: feed.getBoundingClientRect().top + window.scrollY - 72, behavior: 'auto' });
        } catch {
          window.location.href = url;
        } finally {
          feed.removeAttribute('aria-busy');
        }
      };
      feed.addEventListener('click', (event) => {
        const a = event.target.closest('#pagination a[href]');
        if (!a || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        if (a.target && a.target !== '_self') return;
        if (new URL(a.href, location.href).origin !== location.origin) return;
        event.preventDefault();
        load(a.href, true);
      });
      window.addEventListener('popstate', (event) => {
        if (event.state && event.state.feedPjax) load(location.href, false);
      });
    }

  });
})();

// Mobile dock 分区 tab: open the category sheet instead of navigating home;
// without dialog support the anchor keeps working.
(() => {
  const ready = (fn) => document.readyState !== 'loading' ? fn() : document.addEventListener('DOMContentLoaded', fn);
  ready(() => {
    const sheet = document.getElementById('cmx-category-sheet');
    const opener = document.querySelector('[data-cmx-sheet-open]');
    if (!sheet || !opener || typeof sheet.showModal !== 'function') return;
    opener.addEventListener('click', (event) => {
      event.preventDefault();
      sheet.showModal();
    });
    sheet.querySelector('[data-cmx-sheet-close]')?.addEventListener('click', () => sheet.close());
    sheet.addEventListener('click', (event) => {
      if (event.target === sheet) sheet.close();
    });
  });
})();
