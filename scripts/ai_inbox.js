(function () {
  'use strict';

  var MIN_HEIGHT = 50;
  var MAX_HEIGHT = 600;

  // Toolbar commands for an email that isn't in the list. Roundcube asks
  // get_single_uid() which email some of them are for. The others only know the
  // list selection, so initToolbar() handles those.
  var COMMANDS = ['open', 'edit', 'viewsource', 'download', 'print', 'mark', 'copy', 'move', 'delete'];
  var ANSWER_COMMANDS = ['reply', 'reply-all', 'forward', 'forward-inline', 'forward-attachment', 'bounce'];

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
    rcmail.select_all_mode = false; // or requests would be for the whole folder
    unlisted = id;
    rcmail.show_message(id, false, true);
    rcmail.enable_command(COMMANDS, true);
    rcmail.enable_command(ANSWER_COMMANDS, folder !== rcmail.env.drafts_mailbox);
  }

  // The email in the preview pane, if it isn't one selected in the list
  function shownUnlisted() {
    var list = rcmail.message_list;
    // Roundcube clears preview_id when it empties the pane
    return unlisted && rcmail.preview_id === unlisted && !(list && list.get_selection().length) ? unlisted : null;
  }

  function initToolbar() {
    var env = rcmail.env;
    var refreshAfter = null;

    rcmail.addEventListener('get_single_uid', function (data) {
      if (!data.uid) return shownUnlisted() || undefined;
    });

    // Run instead of Roundcube's own command while such an email is shown.
    // The argument is the command's own, or the click event if it has none.
    function handle(command, handler) {
      rcmail.addEventListener('before' + command, function (arg) {
        var id = shownUnlisted();
        if (!id) return;
        handler(id, rcmail.get_message_mailbox(id), arg);
        return false; // skip Roundcube's own
      });
    }

    function post(action, id, data, message) {
      data = rcmail.selection_post_data(data);
      data._uid = [id]; // a list, as folder names can contain commas
      rcmail.http_post(action, data, rcmail.display_message(message, 'loading'));
    }

    // The email leaves its folder: close it, and reload the list because the
    // server assumes that a listed email is gone
    function remove(action, id, data, message) {
      refreshAfter = action;
      post(action, id, data, message);
      rcmail.enable_command(env.message_commands, false);
      rcmail.show_contentframe(false);
    }
    ['move', 'delete', 'mark'].forEach(function (action) {
      rcmail.addEventListener('responseafter' + action, function () {
        if (refreshAfter !== action) return;
        refreshAfter = null;
        rcmail.refresh_list();
      });
    });

    function mark(id, flag) {
      if (flag === 'delete' && env.skip_deleted) {
        remove('mark', id, { _flag: flag }, 'markingmessage');
        return;
      }
      post('mark', id, { _flag: flag }, 'markingmessage');
      if (/flagged$/.test(flag)) {
        var frame = rcmail.get_frame_window(env.contentframe);
        // Not there yet if the email is still loading
        if (frame && frame.document.body) frame.document.body.classList.toggle('status-flagged', flag === 'flagged');
      }
    }

    handle('mark', function (id, folder, flag) {
      if (typeof flag === 'string') mark(id, flag);
    });

    ['move', 'copy'].forEach(function (action) {
      handle(action, function (id, folder, arg) {
        function run(target) {
          if (target === folder) return;
          var data = { _target_mbox: target };
          if (action === 'move') remove(action, id, data, 'movingmessage');
          else post(action, id, data, 'copyingmessage');
        }
        if (typeof arg === 'string') run(arg);
        else rcmail.folder_selector(arg, run);
      });
    });

    // Same rules as Roundcube's delete_messages()
    handle('delete', function (id, folder, event) {
      var destroy = function () { remove('delete', id, {}, 'deletingmessage'); };
      if (env.flag_for_deletion) {
        mark(id, 'delete');
      } else if (!env.trash_mailbox || folder === env.trash_mailbox || (env.delete_junk && folder === env.junk_mailbox)) {
        destroy();
      } else if (event && event.shiftKey) {
        rcmail.confirm_dialog(rcmail.get_label('deletemessagesconfirm'), 'delete', destroy);
      } else {
        remove('move', id, { _target_mbox: env.trash_mailbox }, 'movingmessage');
      }
    });

    ['forward', 'forward-inline', 'forward-attachment'].forEach(function (command) {
      handle(command, function (id, folder, arg) {
        var url = { _forward_uid: parseInt(id, 10), _mbox: folder };
        // The menu's entries have an argument, the button follows the preference
        if (command === 'forward-attachment' || (typeof arg !== 'string' && env.forward_attachment)) url._attachment = 1;
        rcmail.open_compose_step(url);
      });
    });

    handle('print', function (id) {
      rcmail.open_window(rcmail.url('print', rcmail.params_from_uid(id)), true, true);
    });
  }

  // Keep the items current, along with Roundcube's own checks for new mail
  function initRefresh(widget) {
    var request = 0; // number of the latest one
    var clicked = {}; // items to keep if they are resolved, so that Undo stays
    var all = false;

    function addParams(data) {
      data._ai_inbox = ++request;
      data._ai_inbox_keep = Object.keys(clicked).join(',');
      if (all) data._ai_inbox_all = 1;
    }
    rcmail.addEventListener('requestrefresh', addParams);
    rcmail.addEventListener('requestcheck-recent', addParams);

    // An answer from before a status change would undo it on screen
    function dropAnswer() { request += 1; }
    rcmail.addEventListener('plugin.ai_inbox_updated', dropAnswer);

    widget.addEventListener('click', function (e) {
      var button = e.target.closest('.ai-inbox-action');
      if (button) {
        clicked[button.closest('.ai-inbox-item').getAttribute('data-id')] = true;
        dropAnswer();
      } else if (e.target.closest('.ai-inbox-more')) {
        all = true;
        var data = {};
        addParams(data);
        rcmail.http_post('plugin.ai_inbox.refresh', data, rcmail.display_message('', 'loading'));
      }
    });

    rcmail.addEventListener('plugin.ai_inbox_refreshed', function (data) {
      if (data.request !== request) return;
      var fresh = document.createElement('div');
      fresh.innerHTML = data.html;
      var focused = document.activeElement;
      var item = widget.contains(focused) && focused.closest('.ai-inbox-item');

      ['.ai-inbox-header', '.ai-inbox-body'].forEach(function (part) {
        var element = widget.querySelector(part);
        var html = fresh.querySelector(part).innerHTML;
        // Leave it alone if nothing changed
        if (element.innerHTML === html) return;
        var scroll = element.scrollTop;
        element.innerHTML = html;
        element.scrollTop = scroll;
      });

      if (item && !widget.contains(focused)) {
        var button = widget.querySelector('.ai-inbox-item[data-id="' + item.getAttribute('data-id') +
          '"] [data-status="' + focused.getAttribute('data-status') + '"]');
        if (button) button.focus();
      }
    });
  }

  function init() {
    var widget = document.getElementById('ai-inbox-widget');
    if (!widget || typeof rcmail === 'undefined') return;

    var handle = widget.querySelector('.ai-inbox-resize-handle');
    var header = widget.querySelector('.ai-inbox-header');
    var body = widget.querySelector('.ai-inbox-body');
    if (!handle || !body) return;

    // Height and collapsed state are remembered per user in this browser
    function saveState() {
      rcmail.local_storage_set_item('ai_inbox', {
        height: parseInt(body.style.height, 10) || null,
        collapsed: widget.classList.contains('collapsed')
      });
    }
    var saved = rcmail.local_storage_get_item('ai_inbox', {}) || {};
    widget.classList.add('no-animation');
    if (saved.height) body.style.height = Math.max(MIN_HEIGHT, Math.min(MAX_HEIGHT, saved.height)) + 'px';
    widget.classList.toggle('collapsed', !!saved.collapsed);
    void body.offsetHeight; // apply it before animations are back on
    widget.classList.remove('no-animation');

    // Drag-to-resize on the resize handle (top edge)
    var dragging = false;
    var startY = 0;
    var startHeight = 0;

    handle.addEventListener('mousedown', function (e) {
      if (e.button !== 0) return;
      dragging = true;
      startY = e.clientY;
      startHeight = body.offsetHeight;
      widget.classList.add('no-animation');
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
      widget.classList.remove('no-animation');
      saveState();
    });

    // Click-to-toggle collapse on header
    if (header) {
      header.addEventListener('click', function (e) {
        if (e.target.closest('a')) return;
        widget.classList.toggle('collapsed');
        saveState();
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

    initToolbar();
    initRefresh(widget);

    // The server found where an item's email is now
    var requested = null;
    rcmail.addEventListener('plugin.ai_inbox_located', function (data) {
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
      // Always ask the server where it is now. The message list can't tell: it
      // keeps showing an email that a filter or another device has moved.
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
