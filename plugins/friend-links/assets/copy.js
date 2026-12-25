(function () {
  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text);
    }
    return new Promise(function (resolve, reject) {
      var area = document.createElement('textarea');
      area.value = text;
      area.setAttribute('readonly', '');
      area.style.position = 'fixed';
      area.style.top = '-9999px';
      area.style.opacity = '0';
      document.body.appendChild(area);
      area.select();
      try {
        var ok = document.execCommand('copy');
        document.body.removeChild(area);
        ok ? resolve() : reject(new Error('copy failed'));
      } catch (error) {
        document.body.removeChild(area);
        reject(error);
      }
    });
  }

  function showFeedback(button, text, error) {
    var feedback = button._friendLinksFeedback;
    if (!feedback || !feedback.parentNode) {
      feedback = document.createElement('span');
      feedback.className = 'friend-links-copy-feedback';
      feedback.setAttribute('role', 'status');
      button.insertAdjacentElement('afterend', feedback);
      button._friendLinksFeedback = feedback;
    }
    feedback.textContent = text;
    feedback.classList.toggle('is-error', !!error);
    feedback.classList.add('is-visible');
    if (button._friendLinksTimer) window.clearTimeout(button._friendLinksTimer);
    button._friendLinksTimer = window.setTimeout(function () {
      feedback.classList.remove('is-visible');
      if (feedback.parentNode) feedback.parentNode.removeChild(feedback);
      button._friendLinksFeedback = null;
    }, 1600);
  }

  function bind() {
    var buttons = document.querySelectorAll('[data-friend-links-copy]');
    for (var i = 0; i < buttons.length; i++) {
      (function (button) {
        if (button.getAttribute('data-friend-links-bound') === '1') return;
        button.setAttribute('data-friend-links-bound', '1');
        button.addEventListener('click', function () {
          copyText(button.getAttribute('data-friend-links-copy') || '').then(function () {
            showFeedback(button, '复制成功', false);
          }, function () {
            showFeedback(button, '复制失败', true);
          });
        });
      })(buttons[i]);
    }
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bind);
  else bind();
})();
