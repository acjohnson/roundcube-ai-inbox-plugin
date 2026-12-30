(function () {
  'use strict';

  var MIN_HEIGHT = 50;
  var MAX_HEIGHT = 600;
  var KEY_STEP = 20;
  var KEEP_TIME = 5 * 60 * 1000; // how long a resolved item stays, in ms

  // Toolbar commands for an email that isn't in the list. Roundcube asks
  // get_single_uid() which email some of them are for. The others only know the
  // list selection, so initToolbar() handles those.
  var PANEL = 'plugin.ai_inbox.email';
  var COMMANDS = [PANEL, 'open', 'edit', 'viewsource', 'download', 'print', 'mark', 'copy', 'move', 'delete'];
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
    var clicked = {}; // when each item was, to keep it for a while if resolved or snoozed, for Undo
    var show = {}; // what the user asked to see beyond the usual

    function addParams(data) {
      data._ai_inbox = ++request;
      data._ai_inbox_keep = Object.keys(clicked).filter(function (id) {
        return Date.now() - clicked[id] < KEEP_TIME;
      }).join(',');
      if (show.more) data._ai_inbox_all = 1;
      ['snoozed', 'review', 'reviewall', 'skipped', 'skippedall'].forEach(function (what) {
        if (show[what]) data['_ai_inbox_' + what] = 1;
      });
    }
    rcmail.addEventListener('requestrefresh', addParams);
    rcmail.addEventListener('requestcheck-recent', addParams);

    // An answer from before a status change would undo it on screen
    function dropAnswer() { request += 1; }
    rcmail.addEventListener('plugin.ai_inbox_updated', dropAnswer);

    function reload() {
      var data = {};
      addParams(data);
      rcmail.http_post('plugin.ai_inbox.refresh', data, rcmail.display_message('', 'loading'));
    }
    // Tracking an email adds an item, and undoing that removes it. Clearing the
    // skipped emails also closes their list, and undoing that opens it.
    rcmail.addEventListener('plugin.ai_inbox_updated', function (data) {
      if (data.id === 'skipped') {
        show.skipped = data.status === 'active';
        show.skippedall = false;
      }
      if (/^(e|skipped$)/.test(data.id)) reload();
    });

    rcmail.addEventListener('plugin.ai_inbox_decided', reload);
    rcmail.addEventListener('plugin.ai_inbox_changed', reload);

    widget.addEventListener('click', function (e) {
      var button = e.target.closest('.ai-inbox-action[data-status]');
      var more = e.target.closest('.ai-inbox-more');
      if (button) {
        clicked[button.closest('.ai-inbox-item').getAttribute('data-id')] = Date.now();
        dropAnswer();
      } else if (more) {
        // The lists of emails can be closed again
        show[more.getAttribute('data-show')] = more.getAttribute('aria-expanded') !== 'true';
        reload();
      }
    });

    rcmail.addEventListener('plugin.ai_inbox_refreshed', function (data) {
      if (data.request !== request) return;
      var fresh = document.createElement('div');
      fresh.innerHTML = data.html;
      var focused = document.activeElement;
      var inside = widget.contains(focused);
      var item = inside && focused.closest('.ai-inbox-item');
      var shown = inside && focused.getAttribute('data-show');

      ['.ai-inbox-header', '.ai-inbox-body'].forEach(function (part) {
        var element = widget.querySelector(part);
        var html = fresh.querySelector(part).innerHTML;
        // Leave it alone if nothing changed, or while a snooze date is chosen
        if (element.innerHTML === html || element.querySelector('.ai-inbox-item-snooze:focus-within')) return;
        var scroll = element.scrollTop;
        element.innerHTML = html;
        element.scrollTop = scroll;
      });

      if (item && !widget.contains(focused)) {
        // Back to the same button of the same item, or else its title. If the
        // item is gone, to the header, so that keyboard users stay in the widget.
        var again = widget.querySelector('.ai-inbox-item[data-id="' + item.getAttribute('data-id') + '"]');
        var status = focused.getAttribute('data-status');
        var target = again && ((status && again.querySelector('[data-status="' + status + '"]')) ||
          again.querySelector('button.ai-inbox-item-title'));
        (target || widget.querySelector('.ai-inbox-header')).focus();
      } else if (shown && !widget.contains(focused)) {
        var opener = widget.querySelector('[data-show="' + shown + '"]');
        if (opener) opener.focus();
      }
    });
  }

  // The toolbar button, also in the context menu, and the window it opens
  function initPanel() {
    var content = null; // of the window, while it is open
    var dialog;
    var email; // what it is about
    var timer;

    rcmail.register_command(PANEL, function () {
      var uid = rcmail.get_single_uid();
      if (!uid) return;
      email = rcmail.params_from_uid(uid);
      post({ _status: 'show' }, true);
    }, !!rcmail.env.uid);
    // Roundcube turns these on and off along with the selection
    if (rcmail.env.message_commands) rcmail.env.message_commands.push(PANEL);

    function post(data, wait) {
      data._uid = email._uid;
      data._mbox = email._mbox;
      rcmail.http_post(PANEL, data, wait ? rcmail.display_message('', 'loading') : null);
    }

    function value(name) {
      return content.querySelector('[name="' + name + '"]:checked').value;
    }
    function words() {
      var input = content.querySelector('[name="words"]');
      return input ? input.value : '';
    }

    // Say how many emails a rule matches, before it is saved
    function count() {
      clearTimeout(timer);
      content.querySelector('.ai-inbox-panel-count').textContent = '';
      if (value('how') === 'llm') return;
      timer = setTimeout(function () {
        if (content) post({ _status: 'count', _how: value('how'), _words: words() });
      }, 300);
    }
    rcmail.addEventListener('plugin.ai_inbox_counted', function (data) {
      // Ignore an answer about something else than what is there now
      if (!content || data.how !== value('how') || data.words !== words().replace(/\s+/g, ' ').trim()) return;
      content.querySelector('.ai-inbox-panel-count').textContent = data.text;
    });

    function save() {
      post({ _status: value('choice'), _how: value('how'), _words: words() }, true);
      return false; // stay open until the server has confirmed it
    }

    rcmail.addEventListener('plugin.ai_inbox_email', function (data) {
      if (content) { // after a change to a folder or rule
        content.innerHTML = data.html;
        return;
      }
      content = document.createElement('div');
      content.className = 'ai-inbox-panel';
      content.innerHTML = data.html;
      content.addEventListener('click', function (e) {
        var button = e.target.closest('[data-do]');
        if (button) post({ _status: button.getAttribute('data-do'), _rule: button.getAttribute('data-rule') || '' }, true);
      });
      content.addEventListener('change', function (e) {
        if (e.target.name === 'how') count();
      });
      content.addEventListener('input', function (e) {
        if (e.target.name !== 'words') return;
        content.querySelector('[name="how"][value="words"]').checked = true;
        count();
      });
      dialog = rcmail.simple_dialog(content, data.title, save, {
        close: function () {
          window.jQuery(this).remove();
          content = null;
        }
      });
      // Not on "Remove rule", where the window would put it
      content.querySelector('[name="choice"]:checked').focus();
    });

    rcmail.addEventListener('plugin.ai_inbox_decided', function () {
      if (content) dialog.dialog('close');
    });
  }

  // The list of the user's choices in the preferences
  function initLearned() {
    var list = document.querySelector('.ai-inbox-learned');
    if (!list || typeof rcmail === 'undefined') return;

    list.addEventListener('click', function (e) {
      var button = e.target.closest('.ai-inbox-forget');
      if (!button) return;
      rcmail.http_post('plugin.ai_inbox.forget', { _id: button.closest('li').getAttribute('data-id') }, rcmail.display_message('', 'loading'));
    });
    rcmail.addEventListener('plugin.ai_inbox_forgotten', function (data) {
      var item = list.querySelector('[data-id="' + data.id + '"]');
      if (!item) return;
      var next = item.nextElementSibling || item.previousElementSibling;
      var focused = item.contains(document.activeElement);
      item.remove();
      if (!next) document.querySelector('.ai-inbox-learned-none').style.display = '';
      else if (focused) next.querySelector('.ai-inbox-forget').focus();
    });
  }

  function init() {
    initLearned();
    var widget = document.getElementById('ai-inbox-widget');
    if (!widget || typeof rcmail === 'undefined') return;

    var handle = widget.querySelector('.ai-inbox-resize-handle');
    var header = widget.querySelector('.ai-inbox-header');
    var body = widget.querySelector('.ai-inbox-body');
    if (!handle || !header || !body) return;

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
    function setHeight(height) {
      // The handle is at the top, and the widget grows upwards
      body.style.height = Math.max(MIN_HEIGHT, Math.min(MAX_HEIGHT, height)) + 'px';
      setCollapsed(false);
    }

    function setCollapsed(collapsed) {
      widget.classList.toggle('collapsed', collapsed);
      header.setAttribute('aria-expanded', String(!collapsed));
    }
    setCollapsed(!!saved.collapsed);
    void body.offsetHeight; // apply it before animations are back on
    widget.classList.remove('no-animation');

    // Resize with the mouse or touch. Capturing the pointer keeps it going
    // over the preview pane, which is a frame.
    var drag = null;
    handle.addEventListener('pointerdown', function (e) {
      if (e.button !== 0) return;
      drag = { y: e.clientY, height: body.offsetHeight };
      if (e.pointerId) handle.setPointerCapture(e.pointerId);
      widget.classList.add('no-animation');
    });
    handle.addEventListener('pointermove', function (e) {
      if (drag) setHeight(drag.height + drag.y - e.clientY);
    });
    ['pointerup', 'pointercancel'].forEach(function (type) {
      handle.addEventListener(type, function () {
        if (!drag) return;
        drag = null;
        widget.classList.remove('no-animation');
        saveState();
      });
    });

    // Resize with the arrow keys
    handle.addEventListener('keydown', function (e) {
      var step = { ArrowUp: KEY_STEP, ArrowDown: -KEY_STEP }[e.key];
      if (!step) return;
      e.preventDefault();
      setHeight(body.offsetHeight + step);
      saveState();
    });

    // Collapse and expand
    function toggle() {
      setCollapsed(!widget.classList.contains('collapsed'));
      saveState();
    }
    header.addEventListener('click', toggle);
    header.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      e.preventDefault();
      toggle();
    });

    // Show or hide an item's snooze choices
    function toggleSnooze(item, show) {
      var choices = item.querySelector('.ai-inbox-item-snooze');
      var button = item.querySelector('[data-snooze]');
      choices.hidden = !show;
      button.setAttribute('aria-expanded', String(show));
      (show ? choices.querySelector('button') : button).focus();
    }
    widget.addEventListener('keydown', function (e) {
      var choices = e.key === 'Escape' && e.target.closest('.ai-inbox-item-snooze');
      if (choices) toggleSnooze(choices.closest('.ai-inbox-item'), false);
    });

    // The server confirmed a status change
    rcmail.addEventListener('plugin.ai_inbox_updated', function (data) {
      var item = widget.querySelector('.ai-inbox-item[data-id="' + data.id + '"]');
      if (!item) return;
      var hadFocus = item.contains(document.activeElement);
      var snooze = item.querySelector('.ai-inbox-item-snooze'); // emails have none
      if (snooze && !snooze.hidden) toggleSnooze(item, false);
      if (data.status === 'active') item.removeAttribute('data-state');
      else item.setAttribute('data-state', data.status);
      item.classList.toggle('resolved', data.status !== 'active');
      item.querySelector('.ai-inbox-item-note').textContent = data.note;
      if (hadFocus) {
        // The button just used is now hidden: keep keyboard users in place
        item.querySelector(data.status === 'active' ? '[data-status="completed"], [data-status="track"], [data-status="cleared"]' : '[data-status="active"]').focus();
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
      var item = e.target.closest('.ai-inbox-item');
      if (button && button.hasAttribute('data-snooze')) {
        toggleSnooze(item, button.getAttribute('aria-expanded') !== 'true');
        return;
      }
      if (button) {
        var data = { _id: item.getAttribute('data-id'), _status: button.getAttribute('data-status') };
        if (data._status === 'cleared') data._until = button.getAttribute('data-until');
        if (data._status === 'snoozed') {
          var input = item.querySelector('input');
          data._until = button.getAttribute('data-until') || input.value;
          if (!data._until || data._until < input.min) {
            input.focus();
            return;
          }
        }
        rcmail.http_post('plugin.ai_inbox.update', data, rcmail.display_message('', 'loading'));
        return;
      }

      // Anywhere else on an item opens its email
      if (!item || !item.hasAttribute('data-uid') || e.target.closest('.ai-inbox-item-snooze')) return;
      // Always ask the server where it is now. The message list can't tell: it
      // keeps showing an email that a filter or another device has moved.
      requested = item.getAttribute('data-id');
      rcmail.http_post('plugin.ai_inbox.locate', { _id: requested }, rcmail.display_message('', 'loading'));
    });
  }

  // Once Roundcube is ready, which is when it has set its commands
  if (typeof rcmail !== 'undefined') rcmail.addEventListener('init', function () {
    if (rcmail.task === 'mail') initPanel();
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
