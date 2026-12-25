(function () {
    'use strict';

    function init() {
        var update = document.getElementById('program-update');
        var checkButton = document.getElementById('program-update-check');
        var status = document.getElementById('program-update-status');
        var progress = document.getElementById('program-update-progress');
        var filePanel = document.getElementById('program-update-files');
        var notesPanel = document.getElementById('program-update-notes');
        var csrf = document.getElementById('program-update-csrf');

        if (!update || !checkButton || !status || !progress || !filePanel || !notesPanel || !csrf) return;

        function setStatus(state, message) {
            status.dataset.state = state;
            status.textContent = message;
            progress.hidden = state !== 'busy';
        }

        function appendInline(parent, text) {
            var pattern = /(\*\*[^*]+\*\*|`[^`]+`|\[[^\]]+\]\(https?:\/\/[^)\s]+\))/g;
            var last = 0;
            var match;
            while ((match = pattern.exec(text)) !== null) {
                if (match.index > last) parent.append(document.createTextNode(text.slice(last, match.index)));
                var token = match[0];
                if (token.slice(0, 2) === '**') {
                    var strong = document.createElement('strong');
                    strong.textContent = token.slice(2, -2);
                    parent.append(strong);
                } else if (token.charAt(0) === '`') {
                    var code = document.createElement('code');
                    code.textContent = token.slice(1, -1);
                    parent.append(code);
                } else {
                    var linkMatch = /^\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)$/.exec(token);
                    if (linkMatch) {
                        var link = document.createElement('a');
                        link.textContent = linkMatch[1];
                        link.href = linkMatch[2];
                        link.target = '_blank';
                        link.rel = 'noopener noreferrer';
                        parent.append(link);
                    } else {
                        parent.append(document.createTextNode(token));
                    }
                }
                last = pattern.lastIndex;
            }
            if (last < text.length) parent.append(document.createTextNode(text.slice(last)));
        }

        function renderNotesMarkdown(markdown) {
            var body = document.createElement('div');
            body.className = 'program-update-notes-body';
            var lines = String(markdown).replace(/\r\n?/g, '\n').split('\n');
            var list = null;
            var listTag = '';
            var paragraph = [];
            var codeLines = null;

            function flushParagraph() {
                if (!paragraph.length) return;
                var p = document.createElement('p');
                appendInline(p, paragraph.join(' '));
                body.append(p);
                paragraph = [];
            }
            function flushList() {
                list = null;
                listTag = '';
            }
            function flushCode() {
                if (codeLines === null) return;
                var pre = document.createElement('pre');
                var code = document.createElement('code');
                code.textContent = codeLines.join('\n');
                pre.append(code);
                body.append(pre);
                codeLines = null;
            }

            lines.forEach(function (line) {
                if (codeLines !== null) {
                    if (/^\s*```/.test(line)) flushCode();
                    else codeLines.push(line);
                    return;
                }
                if (/^\s*```/.test(line)) {
                    flushParagraph();
                    flushList();
                    codeLines = [];
                    return;
                }
                if (/^\s*$/.test(line)) {
                    flushParagraph();
                    flushList();
                    return;
                }
                var heading = /^(#{1,6})\s+(.*)$/.exec(line);
                if (heading) {
                    flushParagraph();
                    flushList();
                    var level = Math.min(6, Math.max(3, heading[1].length + 2));
                    var title = document.createElement('h' + level);
                    appendInline(title, heading[2].trim());
                    body.append(title);
                    return;
                }
                var bullet = /^\s*[-*+]\s+(.*)$/.exec(line);
                if (bullet) {
                    flushParagraph();
                    if (!list || listTag !== 'ul') {
                        list = document.createElement('ul');
                        listTag = 'ul';
                        body.append(list);
                    }
                    var item = document.createElement('li');
                    appendInline(item, bullet[1]);
                    list.append(item);
                    return;
                }
                var ordered = /^\s*\d+[.)]\s+(.*)$/.exec(line);
                if (ordered) {
                    flushParagraph();
                    if (!list || listTag !== 'ol') {
                        list = document.createElement('ol');
                        listTag = 'ol';
                        body.append(list);
                    }
                    var orderedItem = document.createElement('li');
                    appendInline(orderedItem, ordered[1]);
                    list.append(orderedItem);
                    return;
                }
                flushList();
                paragraph.push(line.trim());
            });
            flushParagraph();
            flushList();
            flushCode();
            return body;
        }

        function renderNotes(notes) {
            notesPanel.replaceChildren();
            if (!notes || typeof notes.markdown !== 'string' || notes.markdown.trim() === '') {
                notesPanel.hidden = true;
                return;
            }
            var header = document.createElement('div');
            header.className = 'program-update-notes-head';
            var title = document.createElement('h3');
            title.textContent = '更新说明';
            header.append(title);
            if (typeof notes.url === 'string' && /^https?:\/\//.test(notes.url)) {
                var link = document.createElement('a');
                link.href = notes.url;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                link.textContent = '在 GitHub 查看 ↗';
                header.append(link);
            }
            notesPanel.append(header, renderNotesMarkdown(notes.markdown));
            notesPanel.hidden = false;
        }

        function renderUpdateFiles(names) {
            var details = document.createElement('details');
            details.className = 'update-file-list';
            details.open = true;

            var summary = document.createElement('summary');
            summary.textContent = '更新文件清单（' + names.length + ' 个）';
            var list = document.createElement('pre');
            list.textContent = names.join('\n');
            details.append(summary, list);

            var form = document.createElement('form');
            form.method = 'post';

            var token = document.createElement('input');
            token.type = 'hidden';
            token.name = 'csrf';
            token.value = csrf.value;

            var action = document.createElement('input');
            action.type = 'hidden';
            action.name = 'action';
            action.value = 'download';

            var button = document.createElement('button');
            button.className = 'primary';
            button.type = 'submit';
            form.id = 'program-update-download';
            button.textContent = '立即在线更新';
            form.append(token, action, button);
            filePanel.replaceChildren(details, form);
        }

        function checkUpdates() {
            checkButton.disabled = true;
            notesPanel.hidden = true;
            notesPanel.replaceChildren();
            setStatus('busy', '正在读取 GitHub 文件清单与更新说明…');

            fetch('/admin/extensions?action=check', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {'Accept': 'application/json'}
            })
                .then(function (response) {
                    return response.json().then(function (data) {
                        if (!response.ok || !data || !data.ok) {
                            throw new Error((data && data.error) || '检查更新失败。');
                        }
                        return data;
                    }, function () {
                        throw new Error('无法读取更新检查结果。');
                    });
                })
                .then(function (data) {
                    renderNotes(data.notes);
                    var revision = data.version ? '（GitHub 文件树 ' + String(data.version).slice(0, 12) + '）' : '';
                    if (!Array.isArray(data.files) || data.files.length === 0) {
                        filePanel.replaceChildren();
                        setStatus('success', '未发现需要更新的程序文件' + revision + '。');
                        return;
                    }
                    renderUpdateFiles(data.files);
                    setStatus('available', '发现 ' + data.files.length + ' 个有差异的文件' + revision + '。');
                })
                .catch(function (error) {
                    setStatus('error', error && error.message ? error.message : '检查更新失败。');
                })
                .finally(function () {
                    checkButton.disabled = false;
                });
        }

        checkButton.addEventListener('click', checkUpdates);

        update.addEventListener('submit', function (event) {
            var form = event.target;
            var message;
            if (form.id === 'program-update-download') {
                message = '正在从 GitHub 下载、校验并覆盖差异文件，请不要关闭页面…';
            } else {
                return;
            }

            var button = form.querySelector('button[type="submit"], button');
            if (button) button.disabled = true;
            setStatus('busy', message);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
