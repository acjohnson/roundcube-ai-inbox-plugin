(function () {
  'use strict';

  var MIN_HEIGHT = 50;
  var MAX_HEIGHT = 600;
  var DRAG_THRESHOLD = 5;

  function init() {
    var widget = document.getElementById('ai-inbox-widget');
    if (!widget) return;

    var header = widget.querySelector('.ai-inbox-header');
    var body = widget.querySelector('.ai-inbox-body');
    if (!header || !body) return;

    // Drag-to-resize + click-to-toggle on header
    var dragging = false;
    var startY = 0;
    var startHeight = 0;
    var moved = 0;

    header.addEventListener('mousedown', function (e) {
      if (e.button !== 0) return;
      if (e.target.closest('a')) return;
      dragging = true;
      moved = 0;
      startY = e.clientY;
      startHeight = body.offsetHeight;
      body.classList.add('dragging');
      e.preventDefault();
    });

    document.addEventListener('mousemove', function (e) {
      if (!dragging) return;
      var delta = e.clientY - startY;
      moved = Math.abs(delta);
      if (moved > DRAG_THRESHOLD) {
        var newHeight = Math.max(MIN_HEIGHT, Math.min(MAX_HEIGHT, startHeight + delta));
        body.style.height = newHeight + 'px';
        widget.classList.remove('collapsed');
      }
    });

    document.addEventListener('mouseup', function () {
      if (!dragging) return;
      dragging = false;
      body.classList.remove('dragging');
      if (moved <= DRAG_THRESHOLD) {
        widget.classList.toggle('collapsed');
      }
    });

    // Click-to-open-email
    var items = widget.querySelectorAll('.ai-inbox-item[data-uid]');
    items.forEach(function (item) {
      item.addEventListener('click', function () {
        var uid = item.getAttribute('data-uid');
        var folder = item.getAttribute('data-folder') || 'INBOX';
        if (typeof rcmail === 'undefined' || !uid) return;
        if (typeof rcmail.select_message === 'function') {
          rcmail.select_message(uid, { folder: folder });
        } else {
          rcmail.command('show-message', { uid: uid, folder: folder });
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
