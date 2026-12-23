(function () {
  'use strict';

  function init() {
    var widget = document.getElementById('ai-inbox-widget');
    if (!widget) return;

    // Collapse/expand toggle
    var header = widget.querySelector('.ai-inbox-header');
    if (header) {
      header.addEventListener('click', function (e) {
        // Don't toggle if clicking on a link inside the header
        if (e.target.closest('a')) return;
        widget.classList.toggle('collapsed');
      });
    }

    // Click-to-open-email
    var items = widget.querySelectorAll('.ai-inbox-item[data-uid]');
    items.forEach(function (item) {
      item.addEventListener('click', function () {
        var uid = item.getAttribute('data-uid');
        var folder = item.getAttribute('data-folder') || 'INBOX';
        if (typeof rcmail !== 'undefined' && uid) {
          rcmail.select_message(uid, { folder: folder });
        }
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
