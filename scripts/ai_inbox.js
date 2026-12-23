(function () {
  'use strict';

  var MIN_HEIGHT = 50;
  var MAX_HEIGHT = 600;

  // Uses get_single_uid(), so these work for an email that isn't in the list.
  // Delete, move, mark and forward need a list selection and stay disabled.
  var PREVIEW_COMMANDS = ['reply', 'reply-all', 'open', 'viewsource', 'download'];

  // Email shown in the preview pane without being selected in the list, in the
  // "uid-folder" form Roundcube uses for lists spanning several folders
  var unlisted = null;

  // Select the email in the message list, if it is there. The preview follows.
  function selectListed(uid, folder) {
    var list = rcmail.message_list;
    if (!list || !rcmail.env.contentframe) return false;

    var id = uid + '-' + folder;
    if (!list.rows[id]) {
      if (rcmail.env.multifolder_listing || rcmail.env.mailbox !== folder || !list.rows[uid]) return false;
      id = uid;
    }
    if (String(list.get_single_selection()) === String(id)) {
      // Selecting it again would be a no-op, so show the preview directly
      rcmail.show_message(id, false, true);
    } else {
      list.select(id);
    }
    return true;
  }

  function openEmail(uid, folder) {
    if (selectListed(uid, folder)) return;

    var id = uid + '-' + folder;
    if (!rcmail.env.contentframe) {
      rcmail.show_message(id); // No preview pane: open the full message
      return;
    }

    // Keep the list as it is, but deselect, so that the toolbar can't act on
    // a different email than the one shown
    if (rcmail.message_list) rcmail.message_list.clear_selection();
    unlisted = id;
    rcmail.show_message(id, false, true);
    rcmail.enable_command(PREVIEW_COMMANDS, folder !== rcmail.env.drafts_mailbox);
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

    // Tell the toolbar which email the preview pane shows
    rcmail.addEventListener('get_single_uid', function (data) {
      // Roundcube clears preview_id when it empties the pane
      if (!data.uid && unlisted && rcmail.preview_id === unlisted) return unlisted;
    });

    // The server found where an item's email is now
    var requested = null;
    rcmail.addEventListener('plugin.ai_inbox_located', function (data) {
      var item = widget.querySelector('.ai-inbox-item[data-id="' + data.id + '"]');
      if (item) {
        item.setAttribute('data-uid', data.uid);
        item.setAttribute('data-folder', data.folder);
      }
      // Ignore a late answer if another item was clicked since
      if (requested === String(data.id)) openEmail(data.uid, data.folder);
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
      requested = null;
      if (selectListed(uid, folder)) return;

      // It may have been moved since the worker saw it, so ask the server
      requested = item.getAttribute('data-id');
      rcmail.http_post('plugin.ai_inbox.locate', { _id: requested }, rcmail.display_message('', 'loading'));
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
