(function () {
  'use strict';

  var page = document.querySelector('.lw');
  if (page) {
    var beforePage = page.previousElementSibling;
    if (beforePage && beforePage.classList.contains('plugin-management-tabs')) {
      beforePage.classList.add('lw-hide-top-tabs');
    }
  }

  document.querySelectorAll('.lw-form').forEach(function (form) {
    form.addEventListener('submit', function () {
      var button = form.querySelector('button[type="submit"]');
      if (button) {
        button.disabled = true;
        button.textContent = '处理中…';
      }
    });
  });

  document.querySelectorAll('[data-lw-toggle]').forEach(function (toggleButton) {
    var target = document.getElementById(toggleButton.getAttribute('data-lw-toggle') || '');
    if (!target) return;
    var openLabel = toggleButton.getAttribute('data-label-open') || '收起配置';
    var closedLabel = toggleButton.textContent;
    toggleButton.addEventListener('click', function () {
      var expanded = toggleButton.getAttribute('aria-expanded') === 'true';
      if (expanded) {
        target.setAttribute('hidden', '');
      } else {
        target.removeAttribute('hidden');
      }
      toggleButton.setAttribute('aria-expanded', expanded ? 'false' : 'true');
      toggleButton.textContent = expanded ? closedLabel : openLabel;
    });
  });

  document.querySelectorAll('[data-lw-copy]').forEach(function (copyButton) {
    var label = copyButton.innerHTML;
    copyButton.addEventListener('click', function () {
      var target = document.querySelector(copyButton.getAttribute('data-lw-copy'));
      var text = target ? target.textContent : '';
      if (!text || !navigator.clipboard) {
        copyButton.textContent = '请手动选择复制';
        return;
      }
      navigator.clipboard.writeText(text).then(function () {
        copyButton.textContent = '已复制';
        setTimeout(function () {
          copyButton.innerHTML = label;
        }, 1500);
      }, function () {
        copyButton.textContent = '复制失败，请手动选择';
      });
    });
  });

  var screen = document.querySelector('[data-lw-screen]');
  if (screen) {
    var refreshSeconds = parseInt(screen.getAttribute('data-lw-refresh') || '0', 10);
    var refreshLabel = screen.querySelector('[data-lw-refresh-label]');
    if (refreshSeconds > 0) {
      var remaining = refreshSeconds;
      window.setInterval(function () {
        if (document.hidden) return;
        remaining -= 1;
        if (refreshLabel) refreshLabel.textContent = remaining > 0 ? remaining + ' 秒后自动刷新' : '正在刷新…';
        if (remaining <= 0) window.location.reload();
      }, 1000);
    }
  }
})();
