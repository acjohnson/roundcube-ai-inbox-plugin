(function () {
  'use strict';

  var MIN_HEIGHT = 50;
  var MAX_HEIGHT = 600;

  function init() {
    var widget = document.getElementById('ai-inbox-widget');
    if (!widget) return;

    var handle = widget.querySelector('.ai-inbox-resize-handle');
    var header = widget.querySelector('.ai-inbox-header');
    var body = widget.querySelector('.ai-inbox-body');
    if (!handle || !body) return;

    // Drag-to-resize on the resize handle (top edge)
    var dragging = false;
    var startY = 0;
    var startHeight = 0;

    handle.addEventListener('mousedown', function (e) {
      if (e.button !== 0) return;
      dragging = true;
      startY = e.clientY;
      startHeight = body.offsetHeight;
      body.classList.add('dragging');
      e.preventDefault();
    });

    document.addEventListener('mousemove', function (e) {
      if (!dragging) return;
      var delta = e.clientY - startY;
      // Handle is at the TOP: dragging down (positive delta) shrinks the body
      var newHeight = Math.max(MIN_HEIGHT, Math.min(MAX_HEIGHT, startHeight - delta));
      body.style.height = newHeight + 'px';
      widget.classList.remove('collapsed');
    });

    document.addEventListener('mouseup', function () {
      if (!dragging) return;
      dragging = false;
      body.classList.remove('dragging');
    });

    // Click-to-toggle collapse on header
    if (header) {
      header.addEventListener('click', function (e) {
        if (e.target.closest('a')) return;
        widget.classList.toggle('collapsed');
      });
    }

    // Click-to-open-email (event delegation for robustness)
    widget.addEventListener('click', function (e) {
      var item = e.target.closest('.ai-inbox-item[data-uid]');
      if (!item) return;
      var uid = parseInt(item.getAttribute('data-uid'), 10);
      var folder = item.getAttribute('data-folder') || 'INBOX';
      if (typeof rcmail === 'undefined' || isNaN(uid)) return;
      if (typeof rcmail.select_message === 'function') {
        rcmail.select_message(uid, { folder: folder });
      } else {
        rcmail.command('show-message', { uid: uid, folder: folder });
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
