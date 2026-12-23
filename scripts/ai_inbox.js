(function () {
  'use strict';

  var MIN_HEIGHT = 50;
  var MAX_HEIGHT = 600;

  function openEmail(uid, folder) {
    var list = rcmail.message_list;

    // Already listed and the preview pane is on: select it like a normal click
    if (list && rcmail.env.contentframe && rcmail.env.mailbox === folder && list.rows[uid]) {
      if (String(list.get_single_selection()) === String(uid)) {
        // Selecting it again would be a no-op, so show the preview directly
        rcmail.show_message(uid, false, true);
      } else {
        list.select(uid);
      }
      return;
    }

    // Otherwise (other folder, other page, search results, no preview pane)
    // open the full message, as double-clicking it in the list would
    var url = rcmail.url('show', {
      _uid: uid,
      _mbox: folder,
      _caps: rcmail.browser_capabilities()
    });
    if (rcmail.env.message_extwin) {
      rcmail.open_window(url, true);
    } else {
      rcmail.location_href(url, window, true);
    }
  }

  function init() {
    var widget = document.getElementById('ai-inbox-widget');
    if (!widget || typeof rcmail === 'undefined') return;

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

    // The server confirmed a status change
    rcmail.addEventListener('plugin.ai_inbox_updated', function (data) {
      var item = widget.querySelector('.ai-inbox-item[data-id="' + data.id + '"]');
      if (!item) return;
      var hadFocus = item.contains(document.activeElement);
      item.classList.toggle('resolved', data.status !== 'active');
      if (hadFocus) {
        // The button just used is now hidden: keep keyboard users in place
        item.querySelector(data.status === 'active' ? '[data-status="completed"]' : '[data-status="active"]').focus();
      }
    });

    widget.addEventListener('click', function (e) {
      var button = e.target.closest('.ai-inbox-action');
      if (button) {
        rcmail.http_post('plugin.ai_inbox.update', {
          _id: button.closest('.ai-inbox-item').getAttribute('data-id'),
          _status: button.getAttribute('data-status')
        }, rcmail.display_message('', 'loading'));
        return;
      }

      // Anywhere else on an item opens its email
      var item = e.target.closest('.ai-inbox-item[data-uid]');
      if (!item) return;
      var uid = parseInt(item.getAttribute('data-uid'), 10);
      var folder = item.getAttribute('data-folder') || 'INBOX';
      if (isNaN(uid)) return;
      openEmail(uid, folder);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
