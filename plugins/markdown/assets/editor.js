(() => {
  const insert = (textarea, before, after, placeholder) => {
    const start = textarea.selectionStart;
    const end = textarea.selectionEnd;
    const selected = textarea.value.slice(start, end) || placeholder;
    textarea.setRangeText(before + selected + after, start, end, 'select');
    textarea.focus();
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
  };

  const addButton = (toolbar, label, title, action) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = label;
    button.title = title;
    button.setAttribute('aria-label', title);
    button.addEventListener('click', action);
    toolbar.append(button);
    return button;
  };

  const copyText = async (text) => {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(text);
      return;
    }
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    document.body.append(textarea);
    textarea.select();
    const copied = document.execCommand('copy');
    textarea.remove();
    if (!copied) throw new Error('copy unavailable');
  };

  const cellText = (cell) => {
    let value;
    if (typeof cell === 'string') {
      value = cell;
    } else {
      const clone = cell.cloneNode(true);
      clone.querySelectorAll('br').forEach((br) => br.replaceWith(' '));
      value = clone.textContent || '';
    }
    return value.replace(/\s+/g, ' ').trim().replace(/\|/g, '\\|');
  };

  const cellAlign = (cell) => {
    const align = String(cell.getAttribute('align') || cell.style?.textAlign || '').toLowerCase();
    return align === 'center' || align === 'right' || align === 'left' ? align : '';
  };

  const rowsToMarkdown = (rows, aligns = []) => {
    const columns = Math.max(...rows.map((row) => row.length));
    if (rows.length < 2 || columns < 2) return null;
    const normalized = rows.map((row) => {
      const cells = row.map(cellText);
      while (cells.length < columns) cells.push('');
      return cells;
    });
    const line = (cells) => '| '.concat(cells.join(' | '), ' |');
    const separators = Array.from({ length: columns }, (_, index) => {
      const align = aligns[index] || '';
      return align === 'center' ? ':---:' : align === 'right' ? '---:' : align === 'left' ? ':---' : '---';
    });
    return [line(normalized[0]), '| '.concat(separators.join(' | '), ' |'), ...normalized.slice(1).map(line)].join('\n');
  };

  const tableFromHtml = (table) => {
    const all = [...table.rows];
    if (all.length < 2) return null;
    const head = table.tHead?.rows[0] || all[0];
    const expand = (row) => {
      const cells = [];
      const aligns = [];
      for (const cell of row.cells) {
        const span = Math.min(8, Math.max(1, cell.colSpan || 1));
        for (let index = 0; index < span; index++) {
          cells.push(index === 0 ? cell : '');
          aligns.push(cellAlign(cell));
        }
      }
      return { cells, aligns };
    };
    const header = expand(head);
    const rows = [header.cells];
    all.forEach((row) => {
      if (row !== head) rows.push(expand(row).cells);
    });
    return rowsToMarkdown(rows, header.aligns);
  };

  const tableFromClipboardHtml = (html) => {
    let body;
    try {
      body = new DOMParser().parseFromString(html, 'text/html').body;
    } catch {
      return null;
    }
    const tables = [...body.querySelectorAll('table')].filter((table) => !table.parentElement?.closest('table'));
    if (!tables.length) return null;
    const rest = body.cloneNode(true);
    rest.querySelectorAll('table').forEach((table) => table.remove());
    if ((rest.textContent || '').replace(/\s+/g, '') !== '') return null;
    const blocks = [];
    for (const table of tables) {
      const markdown = tableFromHtml(table);
      if (markdown === null) return null;
      blocks.push(markdown);
    }
    return blocks.join('\n\n');
  };

  const tableFromText = (text) => {
    const lines = text.replace(/\r\n?/g, '\n').split('\n');
    const output = [];
    let changed = false;
    for (let index = 0; index < lines.length;) {
      const run = [];
      let columns = 0;
      let cursor = index;
      while (cursor < lines.length) {
        const line = lines[cursor];
        if (line.trim() === '' || /^\s/.test(line) || !line.includes('\t')) break;
        if (/^[|`>#]/.test(line) || /^[-*+]\s/.test(line) || /^\d{1,9}[.)]\s/.test(line)) break;
        const cells = line.split('\t');
        if (columns === 0) columns = cells.length;
        if (cells.length !== columns || columns < 2) break;
        run.push(cells);
        cursor++;
      }
      if (run.length >= 2) {
        let rows = run.map((cells) => cells.map((cell) => cell.trim()));
        if (rows[0].length > 2 && rows.every((cells) => cells[cells.length - 1] === '')) {
          rows = rows.map((cells) => cells.slice(0, -1));
        }
        const markdown = rowsToMarkdown(rows);
        if (markdown !== null) {
          if (output.length && output[output.length - 1].trim() !== '') output.push('');
          output.push(markdown);
          if (cursor < lines.length && lines[cursor].trim() !== '') output.push('');
          changed = true;
          index = cursor;
          continue;
        }
      }
      output.push(lines[index]);
      index++;
    }
    return changed ? output.join('\n') : null;
  };

  const pasteMarkdown = (textarea, markdown) => {
    const start = textarea.selectionStart;
    const end = textarea.selectionEnd;
    const before = textarea.value.slice(0, start);
    const after = textarea.value.slice(end);
    const lead = before === '' || before.endsWith('\n\n') ? '' : before.endsWith('\n') ? '\n' : '\n\n';
    const trail = after === '' || after.startsWith('\n\n') ? '' : after.startsWith('\n') ? '\n' : '\n\n';
    textarea.setRangeText(lead + markdown + trail, start, end, 'end');
    textarea.focus();
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
  };

  const enhanceCodeBlocks = (root = document) => {
    root.querySelectorAll('.markdown-body pre').forEach((pre) => {
      if (pre.parentElement?.classList.contains('markdown-code-block')) return;
      const block = document.createElement('div');
      block.className = 'markdown-code-block';
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'markdown-code-copy';
      button.setAttribute('aria-label', '复制代码');
      button.textContent = '复制';
      pre.before(block);
      block.append(button, pre);
    });
  };

  document.addEventListener('click', async (event) => {
    if (!(event.target instanceof Element)) return;
    const button = event.target.closest('.markdown-code-copy');
    if (!button) return;
    const code = button.closest('.markdown-code-block')?.querySelector('pre code');
    if (!code || button.disabled) return;
    const original = button.textContent;
    button.disabled = true;
    try {
      await copyText(code.textContent || '');
      button.textContent = '已复制';
    } catch {
      button.textContent = '复制失败';
    }
    window.setTimeout(() => {
      button.textContent = original;
      button.disabled = false;
    }, 1600);
  });

  const setup = (mount) => {
    const form = mount.closest('form');
    const textarea = form?.querySelector('textarea[name="body"]');
    if (!textarea || textarea.dataset.markdownEditorReady === '1') return;
    textarea.dataset.markdownEditorReady = '1';
    const editor = document.createElement('section');
    editor.className = 'markdown-editor';
    const toolbar = document.createElement('div');
    toolbar.className = 'markdown-editor-toolbar';
    toolbar.setAttribute('role', 'toolbar');
    toolbar.setAttribute('aria-label', 'Markdown 编辑工具');
    const preview = document.createElement('div');
    preview.className = 'markdown-editor-preview';
    preview.setAttribute('aria-live', 'polite');
    let previewRequest = null;
    let previewTimer = null;
    let previewRevision = 0;
    let previewedSource = null;
    const refresh = async () => {
      if (textarea.value === previewedSource) return;
      const source = textarea.value;
      const revision = ++previewRevision;
      previewRequest?.abort();
      previewRequest = new AbortController();
      preview.classList.add('is-loading');
      preview.classList.remove('has-error');
      preview.textContent = '正在生成预览...';
      const csrf = form.querySelector('input[name="csrf"]')?.value || '';
      try {
        const response = await fetch('/markdown/preview', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
          body: new URLSearchParams({ csrf, body: source }),
          signal: previewRequest.signal,
        });
        const html = await response.text();
        if (revision !== previewRevision) return;
        if (!response.ok) throw new Error(html || `HTTP ${response.status}`);
        preview.innerHTML = html || '<p class="markdown-editor-empty">还没有可预览的内容。</p>';
        previewedSource = source;
      } catch (error) {
        if (error.name === 'AbortError' || revision !== previewRevision) return;
        preview.textContent = `预览失败：${error.message || 'Markdown 服务暂时不可用'}`;
        preview.classList.add('has-error');
      } finally {
        if (revision === previewRevision) {
          preview.classList.remove('is-loading');
          previewRequest = null;
        }
      }
    };

    addButton(toolbar, 'B', '粗体', () => insert(textarea, '**', '**', '粗体文本'));
    addButton(toolbar, 'I', '斜体', () => insert(textarea, '*', '*', '斜体文本'));
    addButton(toolbar, 'S', '删除线', () => insert(textarea, '~~', '~~', '删除文本'));
    addButton(toolbar, '</>', '行内代码', () => insert(textarea, '`', '`', '代码'));
    addButton(toolbar, '链', '插入链接', () => insert(textarea, '[', '](https://example.com)', '链接文字'));
    addButton(toolbar, '图', '插入图片', () => insert(textarea, '![', '](https://example.com/image.jpg)', '图片说明'));
    addButton(toolbar, '引', '引用', () => insert(textarea, '> ', '', '引用内容'));
    addButton(toolbar, '列', '无序列表', () => insert(textarea, '- ', '', '列表项目'));
    addButton(toolbar, '序', '有序列表', () => insert(textarea, '1. ', '', '列表项目'));
    addButton(toolbar, '表', '插入表格', () => insert(textarea, '\n| 列 1 | 列 2 |\n| --- | --- |\n| 内容 | 内容 |\n', '', ''));
    addButton(toolbar, '任务', '插入任务列表', () => insert(textarea, '- [ ] ', '', '待办事项'));
    addButton(toolbar, '脚注', '插入脚注', () => insert(textarea, '[^1]', '\n\n[^1]: 脚注内容', ''));
    addButton(toolbar, '代码', '插入代码块', () => insert(textarea, '```\n', '\n```', '代码'));
    const previewButton = addButton(toolbar, '预览', '切换预览', () => {
      const visible = preview.classList.toggle('is-visible');
      previewButton.setAttribute('aria-pressed', visible ? 'true' : 'false');
      if (visible) refresh();
      else {
        clearTimeout(previewTimer);
        previewRequest?.abort();
      }
    });
    previewButton.className = 'markdown-editor-preview-toggle';
    previewButton.setAttribute('aria-pressed', 'false');

    const help = document.createElement('div');
    help.className = 'markdown-editor-help';
    help.textContent = '支持 Markdown：Ctrl+B 粗体，Ctrl+I 斜体，Ctrl+K 链接；网页或表格软件的表格可直接粘贴。';
    editor.append(toolbar, help, preview);
    mount.replaceWith(editor);
    textarea.addEventListener('input', () => {
      if (!preview.classList.contains('is-visible')) return;
      clearTimeout(previewTimer);
      previewTimer = setTimeout(refresh, 600);
    });
    textarea.addEventListener('keydown', (event) => {
      if (!(event.ctrlKey || event.metaKey)) return;
      if (event.key.toLowerCase() === 'b') { event.preventDefault(); insert(textarea, '**', '**', '粗体文本'); }
      if (event.key.toLowerCase() === 'i') { event.preventDefault(); insert(textarea, '*', '*', '斜体文本'); }
      if (event.key.toLowerCase() === 'k') { event.preventDefault(); insert(textarea, '[', '](https://example.com)', '链接文字'); }
    });
    textarea.addEventListener('paste', (event) => {
      const data = event.clipboardData;
      if (!data) return;
      const html = data.getData('text/html');
      if (html) {
        const markdown = tableFromClipboardHtml(html);
        if (markdown !== null) {
          event.preventDefault();
          pasteMarkdown(textarea, markdown);
          return;
        }
      }
      const text = data.getData('text/plain');
      const markdown = text ? tableFromText(text) : null;
      if (markdown !== null) {
        event.preventDefault();
        pasteMarkdown(textarea, markdown);
      }
    });
  };

  document.addEventListener('DOMContentLoaded', () => {
    enhanceCodeBlocks();
    document.querySelectorAll('[data-markdown-editor]').forEach(setup);
  });
})();
