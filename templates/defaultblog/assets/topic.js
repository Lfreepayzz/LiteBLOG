(() => {
  // Open external links in post bodies in a new tab; in-site links and
  // same-page anchors stay in the current tab.
  document.querySelectorAll('.post .body a[href]').forEach((a) => {
    let url;
    try { url = new URL(a.getAttribute('href'), location.href); } catch { return; }
    if ((url.protocol === 'http:' || url.protocol === 'https:') && url.origin !== location.origin) {
      a.target = '_blank';
      a.rel = 'noopener noreferrer';
    }
  });

  const topicId = document.querySelector('.topic-page-heading[data-topic-id], #post-hero[data-topic-id]')?.dataset.topicId;
  if (/^[1-9][0-9]*$/.test(topicId || '')) {
    const recordView = () => fetch(`/topic-views/${topicId}`, {
      method: 'POST',
      credentials: 'same-origin',
    }).catch(() => {});
    const scheduleView = () => 'requestIdleCallback' in window
      ? window.requestIdleCallback(recordView, { timeout: 2000 })
      : window.setTimeout(recordView, 250);
    if (document.readyState === 'complete') scheduleView();
    else window.addEventListener('load', scheduleView, { once: true });
  }

  const pageHeader = document.getElementById('page-header');
  const pageName = document.getElementById('page-name');
  if (pageHeader && pageName) {
    const syncNavigation = () => {
      const scrolled = window.scrollY > pageHeader.offsetHeight - 60;
      pageHeader.classList.toggle('nav-fixed', scrolled);
      pageName.hidden = !scrolled;
    };
    syncNavigation();
    window.addEventListener('scroll', syncNavigation, { passive: true });
    window.addEventListener('resize', syncNavigation);
  }

  const original = document.querySelector('.topic-thread > .post-original');
  const tail = original?.nextElementSibling;
  if (tail?.matches('.default-post-tail')) {
    const topicLink = tail.querySelector('.post-copyright-title');
    const copy = tail.querySelector('[data-copy-topic]');
    const status = tail.querySelector('[role="status"]');
    const copyLink = async () => {
      try {
        await navigator.clipboard.writeText(topicLink.href);
        status.textContent = '已复制帖子链接';
      } catch {
        status.textContent = topicLink.href;
      }
    };
    copy.addEventListener('click', copyLink);
    tail.querySelector('[data-share-topic]').addEventListener('click', async () => {
      if (typeof navigator.share === 'function') {
        try {
          await navigator.share({ title: topicLink.textContent.trim(), url: topicLink.href });
          return;
        } catch (error) {
          if (error.name === 'AbortError') return;
        }
      }
      await copyLink();
    });
  }

  const composer = document.getElementById('reply-composer');
  const textarea = document.getElementById('reply-body');
  const replyTo = document.getElementById('reply-to-post');
  const thread = document.querySelector('.topic-thread');
  if (!thread || !composer || !textarea || !replyTo) return;

  const note = composer.querySelector('.reply-quote-note');
  thread.addEventListener('click', (event) => {
    const button = event.target.closest('.reply-floor');
    const post = button?.closest('article.post[id]');
    if (!post || !/^p\d+$/.test(post.id)) return;

    replyTo.value = post.id.slice(1);
    if (note) {
      note.querySelector('strong').textContent = `回复 ${button.dataset.floor} 楼`;
      note.querySelector('blockquote').textContent = post.querySelector('.body')?.innerText.trim() || '';
      note.hidden = false;
    }
    composer.scrollIntoView({ block: 'start' });
    textarea.focus({ preventScroll: true });
  });
})();

(() => {
  // 正文图片灯箱：点击正文图片放大查看，同一篇内容内的多张图片可左右切换。
  const galleries = new Map();
  document.querySelectorAll('.post .body img').forEach((image) => {
    if (!image.getAttribute('src')) return;
    const post = image.closest('.post');
    if (!post) return;
    let gallery = galleries.get(post);
    if (!gallery) galleries.set(post, gallery = []);
    gallery.push(image);
  });
  if (!galleries.size) return;

  let overlay = null;
  let preview = null;
  let caption = null;
  let counter = null;
  let closeButton = null;
  let gallery = [];
  let index = 0;
  let trigger = null;
  let touchStartX = null;
  const warmed = new Map();

  // 灯箱缩放：点击或滚轮以光标为中心继续放大，放大后按住拖动平移。
  let zoom = 1;
  let panX = 0;
  let panY = 0;
  let drag = null;
  let suppressClick = false;

  const applyTransform = () => {
    preview.style.transform = zoom > 1 ? `translate(${panX}px, ${panY}px) scale(${zoom})` : '';
    overlay.classList.toggle('is-zoomed', zoom > 1);
  };
  const clampPan = () => {
    const maxX = Math.max(0, preview.offsetWidth * zoom / 2);
    const maxY = Math.max(0, preview.offsetHeight * zoom / 2);
    panX = Math.max(-maxX, Math.min(maxX, panX));
    panY = Math.max(-maxY, Math.min(maxY, panY));
  };
  const resetZoom = () => {
    zoom = 1;
    panX = 0;
    panY = 0;
    drag = null;
    suppressClick = false;
    overlay.classList.remove('is-dragging');
    applyTransform();
  };
  const fillZoom = () => {
    const width = preview.offsetWidth || 1;
    const height = preview.offsetHeight || 1;
    return Math.max(window.innerWidth / width, window.innerHeight / height);
  };
  const maxZoom = () => {
    const width = preview.offsetWidth || 1;
    const native = preview.naturalWidth || 0;
    const detail = Math.max(3, Math.min(8, native > 0 ? native / width : 4));
    return Math.min(10, Math.max(detail, fillZoom()));
  };
  const zoomTo = (value, clientX, clientY) => {
    const target = Math.min(maxZoom(), Math.max(1, value));
    if (target === zoom) return;
    if (target <= 1) {
      zoom = 1;
      panX = 0;
      panY = 0;
    } else {
      const ratio = target / zoom;
      const rect = preview.getBoundingClientRect();
      const fx = (clientX - rect.left) / rect.width;
      const fy = (clientY - rect.top) / rect.height;
      panX += (0.5 - fx) * rect.width * (ratio - 1);
      panY += (0.5 - fy) * rect.height * (ratio - 1);
      zoom = target;
      clampPan();
    }
    applyTransform();
  };
  const zoomToCenter = (value) => {
    const target = Math.min(maxZoom(), Math.max(1, value));
    if (target === zoom) return;
    zoom = target;
    panX = 0;
    panY = 0;
    applyTransform();
  };

  const preload = (image) => {
    const src = image.currentSrc || image.src;
    if (!src || warmed.has(src)) return;
    const warm = new Image();
    warm.src = src;
    warmed.set(src, warm);
  };

  const render = () => {
    const image = gallery[index];
    const src = image.currentSrc || image.src;
    const alt = (image.getAttribute('alt') || '').trim();
    preview.src = src;
    preview.alt = alt;
    caption.textContent = alt;
    caption.hidden = !alt;
    counter.textContent = `${index + 1} / ${gallery.length}`;
    if (overlay) resetZoom();
    if (gallery.length > 1) {
      preload(gallery[(index + 1) % gallery.length]);
      preload(gallery[(index - 1 + gallery.length) % gallery.length]);
    }
  };

  const step = (delta) => {
    if (gallery.length < 2) return;
    index = (index + delta + gallery.length) % gallery.length;
    render();
  };

  const close = () => {
    if (!overlay || !overlay.classList.contains('is-open')) return;
    overlay.classList.remove('is-open');
    document.body.classList.remove('default-viewer-open');
    const restore = trigger;
    trigger = null;
    restore?.focus({ preventScroll: true });
  };

  const focusables = () => [...overlay.querySelectorAll('button')].filter((button) => button.getClientRects().length > 0);

  const build = () => {
    overlay = document.createElement('div');
    overlay.className = 'default-image-viewer';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', '图片预览');
    overlay.innerHTML = '<button class="default-image-viewer-close" type="button" aria-label="关闭图片预览"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>'
      + '<button class="default-image-viewer-nav is-prev" type="button" aria-label="上一张"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m15 5-7 7 7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>'
      + '<button class="default-image-viewer-nav is-next" type="button" aria-label="下一张"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 5 7 7-7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>'
      + '<div class="default-image-viewer-count" aria-live="polite"></div>'
      + '<figure><img alt=""><figcaption hidden></figcaption></figure>';
    preview = overlay.querySelector('figure img');
    preview.draggable = false;
    caption = overlay.querySelector('figcaption');
    counter = overlay.querySelector('.default-image-viewer-count');
    closeButton = overlay.querySelector('.default-image-viewer-close');
    overlay.addEventListener('click', (event) => {
      if (event.target === overlay || event.target.closest('.default-image-viewer-close')) close();
      else if (event.target.closest('.default-image-viewer-nav.is-prev')) step(-1);
      else if (event.target.closest('.default-image-viewer-nav.is-next')) step(1);
    });
    overlay.addEventListener('touchstart', (event) => {
      touchStartX = event.touches.length === 1 ? event.touches[0].clientX : null;
    }, { passive: true });
    overlay.addEventListener('touchend', (event) => {
      if (touchStartX === null) return;
      const delta = event.changedTouches[0].clientX - touchStartX;
      touchStartX = null;
      if (zoom > 1) return;
      if (Math.abs(delta) >= 45) step(delta < 0 ? 1 : -1);
    }, { passive: true });
    overlay.addEventListener('wheel', (event) => {
      if (!overlay.classList.contains('is-open')) return;
      event.preventDefault();
      if (drag) return;
      const unit = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? overlay.clientHeight : 1;
      const delta = Math.max(-240, Math.min(240, event.deltaY * unit));
      const factor = Math.min(1.25, Math.max(0.8, Math.exp(-delta * 0.002)));
      zoomTo(zoom * factor, event.clientX, event.clientY);
    }, { passive: false });
    preview.addEventListener('dragstart', (event) => event.preventDefault());
    preview.addEventListener('click', () => {
      if (suppressClick) {
        suppressClick = false;
        return;
      }
      if (zoom <= 1) zoomToCenter(fillZoom());
      else if (zoom >= maxZoom() - 0.001) zoomToCenter(1);
      else zoomToCenter(maxZoom());
    });
    preview.addEventListener('pointerdown', (event) => {
      if (zoom <= 1 || event.button !== 0) return;
      drag = { id: event.pointerId, x: event.clientX, y: event.clientY, panX, panY, moved: false };
      preview.setPointerCapture(event.pointerId);
      overlay.classList.add('is-dragging');
    });
    preview.addEventListener('pointermove', (event) => {
      if (!drag || event.pointerId !== drag.id) return;
      const dx = event.clientX - drag.x;
      const dy = event.clientY - drag.y;
      if (!drag.moved && Math.max(Math.abs(dx), Math.abs(dy)) > 5) drag.moved = true;
      panX = drag.panX + dx;
      panY = drag.panY + dy;
      clampPan();
      applyTransform();
    });
    const stopDrag = (event) => {
      if (!drag || event.pointerId !== drag.id) return;
      if (drag.moved) {
        suppressClick = true;
        window.setTimeout(() => { suppressClick = false; }, 350);
      }
      drag = null;
      overlay.classList.remove('is-dragging');
    };
    preview.addEventListener('pointerup', stopDrag);
    preview.addEventListener('pointercancel', stopDrag);
    document.addEventListener('keydown', (event) => {
      if (!overlay.classList.contains('is-open')) return;
      if (event.key === 'Escape') {
        event.preventDefault();
        close();
      } else if (event.key === 'ArrowLeft') {
        event.preventDefault();
        step(-1);
      } else if (event.key === 'ArrowRight') {
        event.preventDefault();
        step(1);
      } else if (event.key === 'Tab') {
        const list = focusables();
        if (!list.length) return;
        const first = list[0];
        const last = list[list.length - 1];
        if (event.shiftKey && document.activeElement === first) {
          event.preventDefault();
          last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
          event.preventDefault();
          first.focus();
        }
      }
    });
    document.body.appendChild(overlay);
  };

  const open = (images, start, image) => {
    if (!overlay) build();
    gallery = images;
    index = start;
    trigger = image;
    overlay.classList.toggle('is-single', images.length < 2);
    render();
    overlay.classList.add('is-open');
    document.body.classList.add('default-viewer-open');
    closeButton.focus({ preventScroll: true });
  };

  galleries.forEach((images) => {
    images.forEach((image, position) => {
      image.classList.add('default-zoomable');
      image.setAttribute('tabindex', '0');
      image.addEventListener('click', (event) => {
        // 图片被链接包裹时阻止跳转，直接进入预览。
        event.preventDefault();
        open(images, position, image);
      });
      image.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        event.preventDefault();
        open(images, position, image);
      });
    });
  });
})();
