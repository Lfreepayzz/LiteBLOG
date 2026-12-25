(() => {
  'use strict';

  const UPLOAD_URL = '/pan-paste/upload';
  const EXTENSIONS = {
    'image/jpeg': 'jpg',
    'image/png': 'png',
    'image/gif': 'gif',
    'image/webp': 'webp',
    'image/avif': 'avif',
  };

  let toastEl = null;
  let toastTimer = null;

  const showToast = (message, kind, sticky) => {
    if (!document.body) return;
    if (!toastEl) {
      toastEl = document.createElement('div');
      toastEl.className = 'pan-paste-toast';
      toastEl.setAttribute('role', 'status');
      toastEl.setAttribute('aria-live', 'polite');
      const style = toastEl.style;
      style.position = 'fixed';
      style.right = '20px';
      style.bottom = '20px';
      style.zIndex = '100010';
      style.maxWidth = 'min(420px, calc(100vw - 32px))';
      style.padding = '12px 16px';
      style.borderRadius = '8px';
      style.fontSize = '13px';
      style.lineHeight = '1.6';
      style.color = '#fff';
      style.boxShadow = '0 4px 18px rgba(0, 0, 0, .18)';
      style.wordBreak = 'break-word';
      style.display = 'none';
      document.body.appendChild(toastEl);
    }
    if (toastTimer) {
      window.clearTimeout(toastTimer);
      toastTimer = null;
    }
    toastEl.textContent = message;
    toastEl.style.background = kind === 'error' ? '#b23a3a' : (kind === 'success' ? '#177a52' : '#3155d4');
    toastEl.style.display = 'block';
    if (!sticky) {
      toastTimer = window.setTimeout(() => {
        if (toastEl) toastEl.style.display = 'none';
      }, kind === 'error' ? 6000 : 2500);
    }
  };

  const pad2 = (value) => (value < 10 ? '0' : '') + value;

  const makeName = (file, index) => {
    let ext = 'png';
    if (file.type && EXTENSIONS[file.type]) {
      ext = EXTENSIONS[file.type];
    } else if (file.name) {
      const match = String(file.name).match(/\.([A-Za-z0-9]+)$/);
      if (match) ext = match[1].toLowerCase();
    }
    const now = new Date();
    const stamp = now.getFullYear() + pad2(now.getMonth() + 1) + pad2(now.getDate()) + '-'
      + pad2(now.getHours()) + pad2(now.getMinutes()) + pad2(now.getSeconds());
    return 'pan-paste-' + stamp + '-' + (index + 1) + '-' + Math.floor(Math.random() * 9000 + 1000) + '.' + ext;
  };

  const clipboardImages = (data) => {
    const files = [];
    if (!data) return files;
    if (data.items && data.items.length) {
      for (let i = 0; i < data.items.length; i++) {
        const item = data.items[i];
        if (item && item.kind === 'file' && item.type && item.type.indexOf('image/') === 0) {
          const file = item.getAsFile ? item.getAsFile() : null;
          if (file) files.push(file);
        }
      }
    }
    if (!files.length && data.files && data.files.length) {
      for (let i = 0; i < data.files.length; i++) {
        const file = data.files[i];
        if (file && file.type && file.type.indexOf('image/') === 0) files.push(file);
      }
    }
    return files;
  };

  const markdownForm = (target) => {
    if (!target || target.tagName !== 'TEXTAREA' || target.name !== 'body') return null;
    if (target.dataset.markdownEditorReady !== '1') return null;
    return target.closest('form');
  };

  const insertImage = (textarea, url) => {
    const value = textarea.value;
    const start = typeof textarea.selectionStart === 'number' ? textarea.selectionStart : value.length;
    const end = typeof textarea.selectionEnd === 'number' ? textarea.selectionEnd : start;
    const before = value.slice(0, start);
    const after = value.slice(end);
    const leading = before === '' || before.endsWith('\n') ? '' : '\n';
    const trailing = after.startsWith('\n') ? '' : '\n';
    textarea.setRangeText(leading + '![](' + url + ')' + trailing, start, end, 'end');
    textarea.focus();
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
  };

  const uploadOne = async (form, textarea, file, index) => {
    if (file.size > 20971520) throw new Error('图片不能超过 20 MiB。');
    const csrf = form.querySelector('input[name="csrf"]');
    if (!csrf || !csrf.value) throw new Error('未找到表单安全令牌，请刷新页面后重试。');
    const filename = makeName(file, index);
    const payload = new FormData();
    payload.append('csrf', csrf.value);
    payload.append('filename', filename);
    payload.append('file', file, filename);
    let response;
    try {
      response = await fetch(UPLOAD_URL, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        body: payload,
      });
    } catch (error) {
      throw new Error('网络异常，图片上传失败，请稍后重试。');
    }
    const text = await response.text();
    let data = null;
    try {
      data = JSON.parse(text);
    } catch (error) {
      data = null;
    }
    if (!data || typeof data !== 'object') {
      if (response.status === 413) throw new Error('图片太大，超出服务器允许的上传大小。');
      if (response.status === 403) throw new Error('上传请求被拒绝：可能是图片超出服务器大小限制，或页面安全校验已失效，请刷新页面后重试。');
      throw new Error('服务器返回异常（HTTP ' + response.status + '）');
    }
    const url = typeof data.url === 'string' ? data.url.trim() : '';
    if (!response.ok || !/^https?:\/\//i.test(url)) {
      throw new Error(typeof data.error === 'string' && data.error !== '' ? data.error : '图片上传失败（HTTP ' + response.status + '）');
    }
    insertImage(textarea, url);
    return data;
  };

  const uploadImages = (form, textarea, files) => {
    const total = files.length;
    let done = 0;
    const errors = [];
    showToast(total > 1 ? '正在上传图片（共 ' + total + ' 张）…' : '正在上传图片…', 'info', true);
    let chain = Promise.resolve();
    files.forEach((file, index) => {
      chain = chain.then(() => uploadOne(form, textarea, file, index).then(() => {
        done++;
        if (done < total) showToast('正在上传图片（' + done + '/' + total + '）…', 'info', true);
      }, (error) => {
        errors.push(error && error.message ? error.message : '图片上传失败');
      }));
    });
    return chain.then(() => {
      if (errors.length) {
        showToast('上传失败：' + errors[0] + (done > 0 ? '（已成功 ' + done + ' 张）' : ''), 'error', false);
      } else if (total > 1) {
        showToast('已上传并插入 ' + total + ' 张图片', 'success', false);
      } else {
        showToast('图片已上传并插入', 'success', false);
      }
    });
  };

  const handlePaste = (event) => {
    const textarea = event.target;
    const form = markdownForm(textarea);
    if (!form) return;
    const files = clipboardImages(event.clipboardData || window.clipboardData);
    if (!files.length) return;
    event.preventDefault();
    event.stopPropagation();
    if (typeof event.stopImmediatePropagation === 'function') event.stopImmediatePropagation();
    uploadImages(form, textarea, files);
  };

  let dialogEl = null;
  let dialogForm = null;
  let dialogTextarea = null;
  let dialogUploading = false;

  const setDialogStatus = (message, kind) => {
    if (!dialogEl) return;
    const box = dialogEl.querySelector('.pan-ppt-status');
    if (!box) return;
    box.textContent = message || '';
    box.className = 'pan-ppt-status' + (kind ? ' is-' + kind : '');
  };

  const setDialogControls = (busy) => {
    if (!dialogEl) return;
    dialogEl.querySelectorAll('.pan-ppt-upload, .pan-ppt-urlbtn, .pan-ppt-url, .pan-ppt-close, .pan-ppt-file').forEach((el) => {
      el.disabled = busy;
    });
  };

  const trapFocus = (event) => {
    if (!dialogEl) return;
    const focusables = Array.prototype.slice.call(
      dialogEl.querySelectorAll('button:not([disabled]), input:not([disabled]):not([type="file"])')
    );
    if (!focusables.length) return;
    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  };

  const closeDialog = () => {
    if (!dialogEl) return;
    const textarea = dialogTextarea;
    dialogEl.classList.remove('is-open');
    dialogForm = null;
    dialogTextarea = null;
    if (textarea && typeof textarea.focus === 'function') textarea.focus();
  };

  const insertExternalUrl = () => {
    if (!dialogEl || dialogUploading) return;
    const input = dialogEl.querySelector('.pan-ppt-url');
    const url = (input ? input.value : '').trim();
    if (!/^https?:\/\/[^\s]+$/i.test(url)) {
      setDialogStatus('请输入 http:// 或 https:// 开头的完整图片地址。', 'error');
      if (input) input.focus();
      return;
    }
    const textarea = dialogTextarea;
    if (textarea) insertImage(textarea, url);
    closeDialog();
    if (textarea) showToast('已插入外部图片地址', 'success', false);
  };

  const uploadFromDialog = (chosen) => {
    if (!dialogEl || dialogUploading) return;
    if (!chosen.length) return;
    const form = dialogForm;
    const textarea = dialogTextarea;
    if (!form || !textarea) return;
    const files = chosen.filter((file) => file && file.type && file.type.indexOf('image/') === 0);
    if (!files.length) {
      setDialogStatus('只能上传图片文件（JPG、PNG、GIF、WebP、AVIF）。', 'error');
      return;
    }
    const total = files.length;
    let done = 0;
    const errors = [];
    dialogUploading = true;
    setDialogControls(true);
    setDialogStatus(total > 1 ? '正在上传图片（共 ' + total + ' 张）…' : '正在上传图片…', '');
    let chain = Promise.resolve();
    files.forEach((file, index) => {
      chain = chain.then(() => uploadOne(form, textarea, file, index).then(() => {
        done++;
        if (done < total) setDialogStatus('正在上传图片（' + done + '/' + total + '）…', '');
      }, (error) => {
        errors.push(error && error.message ? error.message : '图片上传失败');
      }));
    });
    chain.then(() => {
      dialogUploading = false;
      setDialogControls(false);
      if (!dialogEl) return;
      if (errors.length) {
        setDialogStatus('上传失败：' + errors[0] + (done > 0 ? '（已成功 ' + done + ' 张并插入正文）' : ''), 'error');
      } else {
        closeDialog();
        showToast(total > 1 ? '已上传并插入 ' + total + ' 张图片' : '图片已上传并插入', 'success', false);
      }
    });
  };

  const buildDialog = () => {
    if (dialogEl) return dialogEl;
    const overlay = document.createElement('div');
    overlay.className = 'pan-ppt-overlay';
    overlay.innerHTML = '<div class="pan-ppt-dialog" role="dialog" aria-modal="true" aria-labelledby="pan-ppt-title">'
      + '<header class="pan-ppt-head"><h3 id="pan-ppt-title">插入图片</h3><button type="button" class="pan-ppt-close" aria-label="关闭">×</button></header>'
      + '<div class="pan-ppt-body">'
      + '<section class="pan-ppt-section"><p class="pan-ppt-label">上传本地图片</p>'
      + '<button type="button" class="pan-ppt-upload">选择图片上传</button>'
      + '<small>支持 JPG、PNG、GIF、WebP、AVIF，可一次选择多张，单张不超过 20 MiB。</small>'
      + '<input type="file" class="pan-ppt-file" accept="image/*" multiple hidden></section>'
      + '<div class="pan-ppt-divider"><span>或</span></div>'
      + '<section class="pan-ppt-section"><label class="pan-ppt-label" for="pan-ppt-url">使用外部图片地址</label>'
      + '<div class="pan-ppt-urlrow"><input class="pan-ppt-url" id="pan-ppt-url" type="url" placeholder="https://example.com/image.jpg" autocomplete="off" spellcheck="false">'
      + '<button type="button" class="pan-ppt-urlbtn">插入</button></div></section>'
      + '<p class="pan-ppt-status" role="status" aria-live="polite"></p>'
      + '</div></div>';
    document.body.appendChild(overlay);
    dialogEl = overlay;

    overlay.addEventListener('mousedown', (event) => {
      if (event.target === overlay && !dialogUploading) closeDialog();
    });
    overlay.querySelector('.pan-ppt-close').addEventListener('click', () => {
      if (!dialogUploading) closeDialog();
    });
    overlay.querySelector('.pan-ppt-upload').addEventListener('click', () => {
      if (dialogUploading) return;
      overlay.querySelector('.pan-ppt-file').click();
    });
    overlay.querySelector('.pan-ppt-file').addEventListener('change', (event) => {
      const input = event.currentTarget;
      const chosen = input.files ? Array.prototype.slice.call(input.files) : [];
      input.value = '';
      uploadFromDialog(chosen);
    });
    overlay.querySelector('.pan-ppt-urlbtn').addEventListener('click', insertExternalUrl);
    overlay.querySelector('.pan-ppt-url').addEventListener('keydown', (event) => {
      if (event.key === 'Enter') {
        event.preventDefault();
        insertExternalUrl();
      }
    });
    document.addEventListener('keydown', (event) => {
      if (!dialogEl || !dialogEl.classList.contains('is-open')) return;
      if (event.key === 'Escape') {
        if (!dialogUploading) {
          event.preventDefault();
          closeDialog();
        }
        return;
      }
      if (event.key === 'Tab') trapFocus(event);
    }, true);
    return overlay;
  };

  const openDialog = (form, textarea) => {
    if (!document.body) return;
    buildDialog();
    dialogForm = form;
    dialogTextarea = textarea;
    dialogUploading = false;
    setDialogControls(false);
    setDialogStatus('', '');
    const urlInput = dialogEl.querySelector('.pan-ppt-url');
    if (urlInput) urlInput.value = '';
    const fileInput = dialogEl.querySelector('.pan-ppt-file');
    if (fileInput) fileInput.value = '';
    dialogEl.classList.add('is-open');
    const uploadBtn = dialogEl.querySelector('.pan-ppt-upload');
    if (uploadBtn) uploadBtn.focus();
  };

  const isImageButton = (button) => {
    const label = button.getAttribute('aria-label') || button.getAttribute('title') || '';
    if (label === '插入图片') return true;
    return (button.textContent || '').trim() === '图';
  };

  const handleClick = (event) => {
    const target = event.target;
    if (!(target instanceof Element)) return;
    const button = target.closest('.markdown-editor-toolbar button');
    if (!button || !isImageButton(button)) return;
    const form = button.closest('form');
    if (!form) return;
    const textarea = form.querySelector('textarea[name="body"]');
    if (!textarea || textarea.dataset.markdownEditorReady !== '1') return;
    event.preventDefault();
    event.stopPropagation();
    if (typeof event.stopImmediatePropagation === 'function') event.stopImmediatePropagation();
    openDialog(form, textarea);
  };

  if (document.documentElement.dataset.panPasteUpload === '1') return;
  document.documentElement.dataset.panPasteUpload = '1';
  document.addEventListener('paste', handlePaste, true);
  document.addEventListener('click', handleClick, true);
})();
