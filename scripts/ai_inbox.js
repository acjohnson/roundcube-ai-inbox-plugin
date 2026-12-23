(function () {
  'use strict';

  function loadItems() {
    if (typeof rcmail === 'undefined') return;

    rcmail.set_command_status('ai_inbox', true);
    rcmail.command('plugin.ai_inbox.get_items', { _func: renderItems });
  }

  function renderItems(data) {
    var body = document.getElementById('ai-inbox-body');
    if (!body) return;

    if (data && data.content) {
      body.innerHTML = data.content;
    } else {
      body.innerHTML = '<div class="ai-inbox-empty">No action items</div>';
    }
  }

  function init() {
    if (typeof rcmail === 'undefined') return;

    // Load items when the mailbox view is shown
    rcmail.addEventListener('init', function () {
      if (rcmail.env.task === 'mailbox') {
        loadItems();
      }
    });

    // Also load when switching to mailbox task
    rcmail.addEventListener('taskchange', function (ev) {
      if (ev.task === 'mailbox') {
        loadItems();
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
