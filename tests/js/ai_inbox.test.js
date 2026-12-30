'use strict';

/**
 * Runs the widget script together with Roundcube's real client code
 * (common.js, app.js, list.js). A hand-written fake rcmail could offer methods
 * Roundcube doesn't have, which is how the click handler was once broken.
 *
 * Set ROUNDCUBE_DIR to a Roundcube source checkout. Defaults to the install
 * this plugin sits in (plugins/ai_inbox/).
 */

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const root = path.resolve(__dirname, '../..');
const roundcube = path.resolve(process.env.ROUNDCUBE_DIR || path.join(root, '../..'));
const read = (file) => fs.readFileSync(file, 'utf8');
const scripts = [
  require.resolve('jquery/dist/jquery.js'),
  ...['common.js', 'app.js', 'list.js'].map((f) => path.join(roundcube, 'program/js', f)),
].map(read);
const widgetScript = read(path.join(root, 'scripts/ai_inbox.js'));

function setup(t, { env = {}, uid = '5', listed = ['5', '6'], saved } = {}) {
  const dom = new JSDOM(`<!DOCTYPE html><body>
    <div id="messagelist-content"><table id="messagelist"><thead><tr><th>Subject</th></tr></thead><tbody>
      ${listed.map((id) => `<tr id="rcmrow${id}"><td class="subject">m</td></tr>`).join('')}
    </tbody></table></div>
    <div id="ai-inbox-widget"><div class="ai-inbox-resize-handle" tabindex="0"></div>
      <div class="ai-inbox-header" tabindex="0"></div>
      <div class="ai-inbox-body"><ul>
        <li class="ai-inbox-item" ${uid ? `data-uid="${uid}"` : ''} data-id="7"><button class="ai-inbox-item-title">Task</button>
          <span class="ai-inbox-item-note"></span>
          <div class="ai-inbox-item-actions">
            <button class="ai-inbox-action" data-status="completed">Done</button>
            <button class="ai-inbox-action" data-status="cancelled">Dismiss</button>
            <button class="ai-inbox-action" data-snooze="toggle" aria-expanded="false">Snooze</button>
            <button class="ai-inbox-action" data-status="active">Undo</button></div>
          <div class="ai-inbox-item-snooze" hidden>
            <button class="ai-inbox-action" data-status="snoozed" data-until="2026-12-25">Tomorrow</button>
            <input type="date" min="2026-12-25"><button class="ai-inbox-action" data-status="snoozed">Set</button></div></li>
      </ul></div>
    </div></body>`, { runScripts: 'outside-only', url: 'https://mail.example.com/?_task=mail' });
  t.after(() => dom.window.close());

  const { window } = dom;
  window.focus = () => {}; // not implemented by jsdom
  scripts.forEach((s) => window.eval(s));
  const rcmail = window.eval('window.rcmail = new rcube_webmail(); rcmail');
  rcmail.task = 'mail'; // init() isn't run
  Object.assign(rcmail.env, {
    task: 'mail', comm_path: './?_task=mail', mailbox: 'INBOX', contentframe: 'messagecontframe', messages: {},
    // as app.js sets it on the mail page
    message_commands: ['reply', 'reply-all', 'open', 'move', 'copy', 'delete', 'mark', 'forward', 'forward-inline', 'forward-attachment'],
  }, env);

  Object.assign(rcmail.env.messages, Object.fromEntries(listed.map((id) => [id, {}])));

  const list = new window.rcube_list_widget(window.document.getElementById('messagelist'), {});
  list.init();
  rcmail.message_list = list;
  const selected = [];
  list.addEventListener('select', (l) => {
    rcmail.msglist_select(l); // as Roundcube does
    clearTimeout(rcmail.preview_timer); // it would only show the selected message
    if (l.get_single_selection()) selected.push(String(l.get_single_selection()));
  });

  // Record only the outermost effects; jsdom can't navigate
  const opened = [];
  const record = (how) => (url, target) => opened.push({
    how: how || (target === window ? 'page' : 'preview'), params: new URL(url, window.location.href).searchParams,
  });
  rcmail.location_href = record();
  rcmail.open_window = record('window');
  // The preview frame's window
  rcmail.get_frame_window = () => ({ location: { href: 'about:blank' } });

  const requests = [];
  window.$.ajax = (options) => requests.push(options);
  // Answer a request in the shape Roundcube's JSON output gives to
  // $output->command('plugin...')
  const reply = (command, data, request = requests.pop()) => request.success({ action: 'plugin.x', callbacks: [[command, data]] });
  const located = (uid, folder, request) => reply('plugin.ai_inbox_located', { id: 7, uid, folder }, request);

  if (saved) window.localStorage.setItem('roundcube.anonymous.ai_inbox', JSON.stringify(saved));
  window.eval(widgetScript);
  const doc = window.document;
  // The script waits for DOMContentLoaded if the document is still loading
  if (doc.readyState === 'loading') doc.dispatchEvent(new window.Event('DOMContentLoaded'));

  const q = (s) => doc.querySelector(s);
  const mouse = (el, type, clientY = 0) =>
    el.dispatchEvent(new window.MouseEvent(type, { bubbles: true, button: 0, clientY }));
  return { q, mouse, requests, reply, located, rcmail, list, doc, opened, selected, widget: q('#ai-inbox-widget'), clickItem: () => mouse(q('.ai-inbox-item .ai-inbox-item-title'), 'click') };
}

function assertOpened(opened, how, uid, folder) {
  assert.equal(opened.length, 1);
  assert.equal(opened[0].how, how);
  assert.equal(opened[0].params.get('_action'), how === 'preview' ? 'preview' : 'show');
  assert.equal(opened[0].params.get('_uid'), uid);
  assert.equal(opened[0].params.get('_mbox'), folder);
}

test('asks the server where the email is, then selects it if it is listed', (t) => {
  const w = setup(t);
  w.clickItem();
  // Even though a message with this UID is listed: the list may be out of date
  assert.equal(w.opened.length + w.selected.length, 0);
  const request = w.requests[0];
  assert.equal(request.type, 'POST');
  assert.match(request.url, /_action=plugin\.ai_inbox\.locate/);
  assert.equal(request.data._id, '7');

  w.located(5, 'INBOX');
  assert.deepEqual(w.selected, ['5']);
  assert.equal(w.opened.length, 0);
});

test('an email moved by another program opens where it is now, although still listed', (t) => {
  const w = setup(t);
  w.clickItem();
  w.located(3, 'Archive');
  assertOpened(w.opened, 'preview', '3', 'Archive');
  assert.equal(w.selected.length, 0);
});

test('clicking the item of the selected message shows its preview again', (t) => {
  const w = setup(t);
  w.clickItem();
  w.located(5, 'INBOX');
  w.clickItem();
  w.located(5, 'INBOX');
  assertOpened(w.opened, 'preview', '5', 'INBOX');
});

test('selects a message in a list that spans folders', (t) => {
  const w = setup(t, { env: { multifolder_listing: true }, listed: ['5-Archive', '5-INBOX'] });
  w.clickItem();
  w.located(5, 'INBOX');
  assert.deepEqual(w.selected, ['5-INBOX']);
});

for (const [name, uid, folder] of [
  ['in another folder, even if the same UID is listed here', 5, 'R&-D/Bills-2026'],
  ['that is not on the current list page', 99, 'INBOX'],
]) {
  test(`previews a message ${name}`, (t) => {
    const w = setup(t);
    w.clickItem();
    w.located(uid, folder);
    assertOpened(w.opened, 'preview', String(uid), folder);
    assert.equal(w.selected.length, 0);
  });
}

test('only the last clicked item opens', (t) => {
  const w = setup(t);
  w.clickItem();
  const late = w.requests.pop();
  w.q('.ai-inbox-item').setAttribute('data-id', '8');
  w.clickItem();
  w.located(3, 'Archive', late);
  assert.equal(w.opened.length + w.selected.length, 0);
});

test('the toolbar acts on the previewed message, never on the one selected before', (t) => {
  const w = setup(t, { uid: '99' });
  const enabled = () => ['reply', 'open', 'delete', 'move', 'forward'].filter((c) => w.rcmail.commands[c]);
  w.list.select('6');
  assert.equal(w.rcmail.get_single_uid(), '6');

  w.clickItem();
  w.located(3, 'Archive');
  assert.deepEqual(Array.from(w.list.get_selection()), []);
  assert.deepEqual(enabled(), ['reply', 'open', 'delete', 'move', 'forward']);
  const compose = [];
  w.rcmail.open_compose_step = (url) => compose.push([url._reply_uid, url._mbox]);
  w.rcmail.command('reply');
  assert.deepEqual(compose, [['3-Archive', 'Archive']]);

  // Back to normal once the user picks something in the list, or nothing
  w.list.select('6');
  assert.equal(w.rcmail.get_single_uid(), '6');
  assert.deepEqual(enabled(), ['reply', 'open', 'delete', 'move', 'forward']);
  w.list.clear_selection();
  assert.equal(w.rcmail.get_single_uid(), null);
  assert.deepEqual(enabled(), []);
});

// Shows an email from another folder, after the user had selected all
function preview(t, folder = 'Archive', env = {}) {
  const w = setup(t, { env: { trash_mailbox: 'Trash', drafts_mailbox: 'Drafts', delimiter: '/', ...env } });
  w.rcmail.enable_command('select-all', true);
  w.rcmail.command('select-all');
  assert.equal(w.rcmail.select_all_mode, true);
  w.clickItem();
  w.located(3, folder);
  w.run = (command, arg, event) => {
    w.requests.length = 0;
    w.rcmail.command(command, arg, null, event);
    return w.requests.map(({ url, data }) => {
      assert.deepEqual(Array.from(data._uid), [`3-${folder}`]);
      assert.equal(data._mbox, 'INBOX'); // the list the reply is about
      return [/_action=(\w+)/.exec(url)[1], data._target_mbox || data._flag];
    });
  };
  w.refreshed = 0;
  w.rcmail.refresh_list = () => { w.refreshed += 1; };
  return w;
}

test('forwards the previewed message, not the list selection', (t) => {
  for (const [command, arg, preference, attachment] of [
    ['forward', '', 0, undefined], ['forward', '', 1, 1],
    ['forward-inline', 'sub', 1, undefined], ['forward-attachment', 'sub', 0, 1],
  ]) {
    const w = preview(t, 'Archive', { forward_attachment: preference });
    const compose = [];
    w.rcmail.open_compose_step = (url) => compose.push([url._forward_uid, url._mbox, url._attachment]);
    w.run(command, arg);
    assert.deepEqual(compose, [[3, 'Archive', attachment]]);
  }
});

test('marks, copies and moves only the previewed message', (t) => {
  const w = preview(t, 'Bills, 2026');
  assert.deepEqual(w.run('mark', 'unread'), [['mark', 'unread']]);
  assert.deepEqual(w.run('copy', 'INBOX'), [['copy', 'INBOX']]);
  assert.deepEqual(w.run('move', 'Bills, 2026'), []);
  assert.ok(w.rcmail.commands.delete);

  // The button asks for a folder
  const event = new w.doc.defaultView.MouseEvent('click');
  w.rcmail.folder_selector = (e, done) => { assert.equal(e, event); done('INBOX'); };
  assert.deepEqual(w.run('move', '', event), [['move', 'INBOX']]);
  // It is gone from the pane, and the list reloads once the server is done
  assert.equal(w.rcmail.get_single_uid(), null);
  assert.ok(!w.rcmail.commands.delete);
  assert.equal(w.refreshed, 0);
  w.requests[0].success({ action: 'move' });
  assert.equal(w.refreshed, 1);
});

test('deletes only the previewed message, by the same rules as Roundcube', (t) => {
  assert.deepEqual(preview(t).run('delete'), [['move', 'Trash']]);
  assert.deepEqual(preview(t, 'Trash').run('delete'), [['delete', undefined]]);
  assert.deepEqual(preview(t, 'Archive', { trash_mailbox: null }).run('delete'), [['delete', undefined]]);
  assert.deepEqual(preview(t, 'Junk', { junk_mailbox: 'Junk' }).run('delete'), [['move', 'Trash']]);
  assert.deepEqual(preview(t, 'Junk', { junk_mailbox: 'Junk', delete_junk: true }).run('delete'), [['delete', undefined]]);
  assert.deepEqual(preview(t, 'Archive', { flag_for_deletion: true, skip_deleted: true }).run('delete'), [['mark', 'delete']]);

  const w = preview(t);
  let confirm;
  w.rcmail.confirm_dialog = (text, button, done) => { confirm = done; };
  const shift = new w.doc.defaultView.MouseEvent('click', { shiftKey: true });
  assert.deepEqual(w.run('delete', '', shift), []);
  confirm();
  assert.match(w.requests[0].url, /_action=delete/);
});

test('a selected message is still handled by Roundcube itself', (t) => {
  const w = preview(t);
  w.list.select('6');
  w.requests.length = 0;
  w.rcmail.command('move', 'Archive');
  assert.equal(w.requests[0].data._uid, '6');
});

test('drafts cannot be answered or forwarded', (t) => {
  const w = preview(t, 'Drafts');
  assert.deepEqual(['reply', 'forward', 'delete'].filter((c) => w.rcmail.commands[c]), ['delete']);
});

test('opens the full message when there is no preview pane', (t) => {
  const w = setup(t, { env: { contentframe: null } });
  w.clickItem();
  w.located(5, 'INBOX');
  assertOpened(w.opened, 'page', '5', 'INBOX');
});

test('without a preview pane, respects the "open message in a new window" preference', (t) => {
  const w = setup(t, { env: { contentframe: null, message_extwin: 1 } });
  w.clickItem();
  w.located(5, 'INBOX');
  assertOpened(w.opened, 'window', '5', 'INBOX');
});

test('items without a source email are not clickable', (t) => {
  const w = setup(t, { uid: null });
  w.clickItem();
  assert.equal(w.opened.length + w.selected.length + w.requests.length, 0);
});

test('header click collapses and expands the widget', (t) => {
  const w = setup(t);
  w.mouse(w.q('.ai-inbox-header'), 'click');
  assert.ok(w.widget.classList.contains('collapsed'));
  w.mouse(w.q('.ai-inbox-header'), 'click');
  assert.ok(!w.widget.classList.contains('collapsed'));
});

test('dragging the handle resizes within limits and stops on release', (t) => {
  const w = setup(t);
  const body = w.q('.ai-inbox-body');
  Object.defineProperty(body, 'offsetHeight', { value: 300 });
  const handle = w.q('.ai-inbox-resize-handle');
  w.mouse(handle, 'pointerdown', 500);
  w.mouse(handle, 'pointermove', 400);
  assert.equal(body.style.height, '400px');
  w.mouse(handle, 'pointermove', -1000);
  assert.equal(body.style.height, '600px');
  w.mouse(handle, 'pointermove', 2000);
  assert.equal(body.style.height, '50px');
  w.mouse(handle, 'pointerup', 2000);
  w.mouse(handle, 'pointermove', 500);
  assert.equal(body.style.height, '50px');
});

test('Done, Dismiss and Undo post the new status and do not open the email', (t) => {
  const w = setup(t);
  for (const status of ['completed', 'cancelled', 'active']) {
    w.mouse(w.q(`[data-status="${status}"]`), 'click');
    const request = w.requests.pop();
    assert.equal(request.type, 'POST');
    assert.match(request.url, /_action=plugin\.ai_inbox\.update/);
    assert.equal(request.data._id, '7');
    assert.equal(request.data._status, status);
  }
  assert.equal(w.opened.length + w.selected.length, 0);
});

test('an item changes only once the server confirms, and Undo brings it back', (t) => {
  const w = setup(t);
  const item = w.q('.ai-inbox-item');
  const done = w.q('[data-status="completed"]');
  const undo = w.q('[data-status="active"]');
  const reply = (status) => w.reply('plugin.ai_inbox_updated', { id: 7, status, note: '' });

  done.focus();
  w.mouse(done, 'click');
  assert.ok(!item.classList.contains('resolved'));
  reply('completed');
  assert.ok(item.classList.contains('resolved'));
  assert.equal(w.doc.activeElement, undo);

  w.mouse(undo, 'click');
  reply('active');
  assert.ok(!item.classList.contains('resolved'));
  assert.equal(w.doc.activeElement, done);
});

const page = (items, time = '2h ago') => `<div class="ai-inbox-resize-handle"></div><div class="ai-inbox-header">${time}</div><div class="ai-inbox-body">${items}</div>`;
const row = (id, title) => `<li class="ai-inbox-item" data-id="${id}"><button class="ai-inbox-item-title">${title}</button><button class="ai-inbox-action" data-status="completed">Done</button></li>`;

// Roundcube's own check for new mail
function check(w, how = 'refresh') {
  w.rcmail.env.lastrefresh = new Date();
  w.rcmail.set_busy(false);
  w.rcmail[how]();
  const request = w.requests.pop();
  return { data: request.data, answer: (html, number = request.data._ai_inbox) => w.reply('plugin.ai_inbox_refreshed', { request: number, html }, request) };
}

test('the list updates with each mail check, keeping focus, scroll position and height', (t) => {
  const w = setup(t);
  const body = w.q('.ai-inbox-body');
  for (const how of ['refresh', 'checkmail']) {
    body.style.height = '200px';
    w.q('[data-id="7"] [data-status="completed"]').focus();
    body.scrollTop = 40;
    check(w, how).answer(page(row(8, how) + row(7, 'Task'), 'just now'));
    assert.equal(w.q('.ai-inbox-item .ai-inbox-item-title').textContent, how);
    assert.equal(w.q('.ai-inbox-header').textContent, 'just now');
    assert.equal(w.doc.activeElement, w.q('[data-id="7"] [data-status="completed"]'));
    assert.equal(body.scrollTop, 40);
    assert.equal(body.style.height, '200px');
    w.doc.activeElement.blur();
  }
  // Nothing is replaced if nothing changed
  const item = w.q('.ai-inbox-item');
  check(w).answer(page(row(8, 'checkmail') + row(7, 'Task'), '1m ago'));
  assert.equal(w.q('.ai-inbox-item'), item);
  assert.equal(w.q('.ai-inbox-header').textContent, '1m ago');
  // The header still works
  w.mouse(w.q('.ai-inbox-header'), 'click');
  assert.ok(w.widget.classList.contains('collapsed'));
});

test('an update from before a status change is ignored, and resolved items are asked for again', (t) => {
  const w = setup(t);
  const early = check(w);
  assert.equal(early.data._ai_inbox_keep, '');
  w.mouse(w.q('[data-status="completed"]'), 'click');
  const update = w.requests.pop();
  early.answer(page(row(8, 'Old answer')));
  const between = check(w);
  assert.equal(between.data._ai_inbox_keep, '7');
  w.reply('plugin.ai_inbox_updated', { id: 7, status: 'completed', note: '' }, update);
  between.answer(page(row(8, 'Old answer')));
  assert.equal(w.q('.ai-inbox-item .ai-inbox-item-title').textContent, 'Task');
  assert.ok(w.q('.ai-inbox-item').classList.contains('resolved'));

  check(w).answer(page(row(8, 'New')));
  assert.equal(w.q('.ai-inbox-item .ai-inbox-item-title').textContent, 'New');
});

test('a resolved item goes away 5 minutes after the last click on it', (t) => {
  const w = setup(t);
  const { Date } = w.doc.defaultView;
  let now = Date.now();
  Date.now = () => now;
  const minutes = (n) => { now += n * 60000; };
  const click = (status) => {
    w.mouse(w.q(`[data-status="${status}"]`), 'click');
    w.reply('plugin.ai_inbox_updated', { id: 7, status, note: '' }, w.requests.pop());
  };
  click('completed');
  minutes(4);
  assert.equal(check(w).data._ai_inbox_keep, '7');
  click('active');
  click('cancelled');
  minutes(4);
  assert.equal(check(w).data._ai_inbox_keep, '7');
  minutes(1);
  w.q('.ai-inbox-item [data-status="active"]').focus();
  const late = check(w);
  assert.equal(late.data._ai_inbox_keep, '');
  late.answer(page(row(8, 'Rest')));
  assert.equal(w.q('[data-id="7"]'), null);
  assert.equal(w.doc.activeElement, w.q('.ai-inbox-header'));
});

test('"Show more" loads the rest and later updates keep it', (t) => {
  const w = setup(t);
  const first = check(w);
  assert.equal(first.data._ai_inbox_all, undefined);
  first.answer(page(row(7, 'Task') + '<button class="ai-inbox-more" data-show="more">Show 9 more</button>'));
  w.mouse(w.q('.ai-inbox-more'), 'click');
  const request = w.requests.pop();
  assert.equal(request.type, 'POST');
  assert.match(request.url, /_action=plugin\.ai_inbox\.refresh/);
  assert.equal(request.data._ai_inbox_all, 1);
  w.reply('plugin.ai_inbox_refreshed', { request: request.data._ai_inbox, html: page(row(7, 'Task') + row(8, 'Rest')) }, request);
  assert.equal(w.doc.querySelectorAll('.ai-inbox-item').length, 2);
  assert.equal(check(w).data._ai_inbox_all, 1);
});

test('height and collapsed state are remembered', (t) => {
  const stored = (w) => JSON.parse(w.doc.defaultView.localStorage.getItem('roundcube.anonymous.ai_inbox'));
  let w = setup(t);
  assert.ok(!w.widget.classList.contains('collapsed'));
  assert.equal(w.q('.ai-inbox-body').style.height, '');
  Object.defineProperty(w.q('.ai-inbox-body'), 'offsetHeight', { value: 300 });
  w.mouse(w.q('.ai-inbox-resize-handle'), 'pointerdown', 500);
  w.mouse(w.q('.ai-inbox-resize-handle'), 'pointermove', 400);
  w.mouse(w.q('.ai-inbox-resize-handle'), 'pointerup', 400);
  assert.deepEqual(stored(w), { height: 400, collapsed: false });
  w.mouse(w.q('.ai-inbox-header'), 'click');
  assert.deepEqual(stored(w), { height: 400, collapsed: true });

  w = setup(t, { saved: stored(w) });
  assert.ok(w.widget.classList.contains('collapsed'));
  assert.equal(w.q('.ai-inbox-body').style.height, '400px');
  assert.ok(!w.widget.classList.contains('no-animation'));
  w = setup(t, { saved: { height: 9999, collapsed: false } });
  assert.equal(w.q('.ai-inbox-body').style.height, '600px');
});

const key = (w, el, name) => {
  const event = new w.doc.defaultView.KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true });
  el.dispatchEvent(event);
  return event.defaultPrevented;
};

test('the keyboard collapses, expands and resizes the widget', (t) => {
  const w = setup(t);
  const header = w.q('.ai-inbox-header');
  assert.equal(header.getAttribute('aria-expanded'), 'true');
  assert.ok(key(w, header, 'Enter'));
  assert.ok(w.widget.classList.contains('collapsed'));
  assert.equal(header.getAttribute('aria-expanded'), 'false');
  assert.ok(key(w, header, ' '));
  assert.ok(!w.widget.classList.contains('collapsed'));
  assert.ok(!key(w, header, 'Tab'));

  const body = w.q('.ai-inbox-body');
  Object.defineProperty(body, 'offsetHeight', { value: 300 });
  key(w, w.q('.ai-inbox-resize-handle'), 'ArrowUp');
  assert.equal(body.style.height, '320px');
  key(w, w.q('.ai-inbox-resize-handle'), 'ArrowDown');
  assert.equal(body.style.height, '280px');
});

test('Snooze offers dates, posts the chosen one and never opens the email', (t) => {
  const w = setup(t);
  const toggle = w.q('[data-snooze]');
  const choices = w.q('.ai-inbox-item-snooze');
  w.mouse(toggle, 'click');
  assert.ok(!choices.hidden);
  assert.equal(toggle.getAttribute('aria-expanded'), 'true');
  assert.equal(w.doc.activeElement, w.q('[data-until]'));
  key(w, w.doc.activeElement, 'Escape');
  assert.ok(choices.hidden);
  assert.equal(w.doc.activeElement, toggle);

  w.mouse(toggle, 'click');
  const set = choices.lastElementChild;
  const input = choices.querySelector('input');
  w.mouse(input, 'click');
  w.mouse(set, 'click'); // no date yet
  input.value = '2026-12-24'; // too early
  w.mouse(set, 'click');
  assert.equal(w.requests.length, 0);
  assert.equal(w.doc.activeElement, input);
  input.value = '2027-01-15';
  w.mouse(set, 'click');
  assert.equal(w.requests[0].data._status, 'snoozed');
  assert.equal(w.requests.pop().data._until, '2027-01-15');
  w.mouse(w.q('[data-until]'), 'click');
  const request = w.requests.pop();
  assert.equal(request.data._until, '2026-12-25');

  w.reply('plugin.ai_inbox_updated', { id: 7, status: 'snoozed', note: 'Snoozed until Friday' }, request);
  assert.ok(choices.hidden);
  assert.ok(w.q('.ai-inbox-item').classList.contains('resolved'));
  assert.equal(w.q('.ai-inbox-item-note').textContent, 'Snoozed until Friday');
  assert.equal(w.doc.activeElement, w.q('.ai-inbox-item-actions [data-status="active"]'));
  assert.equal(check(w).data._ai_inbox_keep, '7');
});

test('an update does not close the snooze choices while they are in use', (t) => {
  const w = setup(t);
  w.mouse(w.q('[data-snooze]'), 'click');
  check(w).answer(page(row(8, 'New'), 'just now'));
  assert.ok(!w.q('.ai-inbox-item-snooze').hidden);
  assert.equal(w.q('.ai-inbox-header').textContent, 'just now');
  w.doc.activeElement.blur();
  check(w).answer(page(row(8, 'New'), 'just now'));
  assert.equal(w.q('.ai-inbox-item').getAttribute('data-id'), '8');
});

test('an email to review is decided on, then the list reloads', (t) => {
  const w = setup(t);
  const list = (open, state) => `<div class="ai-inbox-header"></div><div class="ai-inbox-body">
    <button class="ai-inbox-more" data-show="review" aria-expanded="${open}">Needs review</button>
    ${open ? `<li class="ai-inbox-item${state ? ' resolved' : ''}" data-id="e3" data-uid="5"><button class="ai-inbox-item-title">Mail</button>
      <span class="ai-inbox-item-note"></span><div class="ai-inbox-item-actions"><button class="ai-inbox-action" data-status="track">Track</button>
      <button class="ai-inbox-action" data-status="active">Undo</button></div></li>` : ''}</div>`;
  check(w).answer(list(false));
  w.q('[data-show]').focus();
  w.mouse(w.q('[data-show]'), 'click');
  let request = w.requests.pop();
  assert.equal(request.data._ai_inbox_review, 1);
  w.reply('plugin.ai_inbox_refreshed', { request: request.data._ai_inbox, html: list(true) }, request);
  assert.equal(w.doc.activeElement, w.q('[data-show]'));

  w.mouse(w.q('[data-status="track"]'), 'click');
  request = w.requests.pop();
  assert.equal(request.data._id, 'e3');
  w.q('[data-status="track"]').focus();
  w.reply('plugin.ai_inbox_updated', { id: 'e3', status: 'track', note: 'Added' }, request);
  assert.equal(w.q('.ai-inbox-item').getAttribute('data-state'), 'track');
  assert.equal(w.doc.activeElement, w.q('.ai-inbox-item [data-status="active"]'));
  request = w.requests.pop();
  assert.equal(request.data._ai_inbox_keep, 'e3');
  assert.equal(request.data._ai_inbox_review, 1);

  w.mouse(w.q('[data-show]'), 'click'); // closes it again
  assert.equal(w.requests.pop().data._ai_inbox_review, undefined);
});

test('clearing the skipped emails closes their list, and undo opens it again', (t) => {
  const w = setup(t);
  const list = (cleared) => `<div class="ai-inbox-header" tabindex="0"></div><div class="ai-inbox-body">
    <button class="ai-inbox-more" data-show="skipped" aria-expanded="${!cleared}">Skipped emails</button>
    <div class="ai-inbox-item${cleared ? ' resolved' : ''}" data-id="skipped"><span class="ai-inbox-item-note"></span>
      <button class="ai-inbox-action" data-status="cleared" data-until="132">Clear list</button>
      <button class="ai-inbox-action" data-status="active">Undo</button></div>
    ${cleared ? '' : '<button class="ai-inbox-more" data-show="skippedall">Show 82 more</button>'}</div>`;
  const refreshed = (html) => {
    const request = w.requests.pop();
    w.reply('plugin.ai_inbox_refreshed', { request: request.data._ai_inbox, html }, request);
    return request.data;
  };
  const click = (selector) => { w.q(selector).focus(); w.mouse(w.q(selector), 'click'); };
  check(w).answer(list(true));
  click('[data-show="skipped"]');
  assert.equal(refreshed(list(false))._ai_inbox_skipped, 1);
  click('[data-show="skippedall"]');
  assert.equal(refreshed(list(false))._ai_inbox_skippedall, 1);

  click('[data-status="cleared"]');
  let request = w.requests.pop();
  assert.deepEqual([request.data._id, request.data._status, request.data._until], ['skipped', 'cleared', '132']);
  w.reply('plugin.ai_inbox_updated', { id: 'skipped', status: 'cleared', note: 'Skipped emails cleared' }, request);
  let data = refreshed(list(true));
  assert.equal(data._ai_inbox_keep, 'skipped');
  assert.equal(data._ai_inbox_skipped, undefined);
  assert.equal(data._ai_inbox_skippedall, undefined);
  assert.equal(w.doc.activeElement, w.q('[data-id="skipped"] [data-status="active"]'));

  click('[data-id="skipped"] [data-status="active"]');
  request = w.requests.pop();
  w.reply('plugin.ai_inbox_updated', { id: 'skipped', status: 'active', note: '' }, request);
  assert.equal(w.doc.activeElement, w.q('[data-status="cleared"]'));
  assert.equal(refreshed(list(false))._ai_inbox_skipped, 1);
});

const panel = (rule = '') => `${rule}
  <label><input type="radio" name="choice" value="track" checked>Track</label><label><input type="radio" name="choice" value="skip">Skip</label>
  <label><input type="radio" name="how" value="llm" checked>LLM</label><label><input type="radio" name="how" value="words">Words</label>
  <input type="text" name="words" value="Disk full"><label><input type="radio" name="how" value="sender">Sender</label>
  <p class="ai-inbox-panel-count"></p>`;

// Opens the window from the toolbar. jQuery UI isn't part of these tests.
function openPanel(w) {
  const dialogs = [];
  w.rcmail.simple_dialog = (content, title, save, options) => {
    w.doc.body.appendChild(content);
    const dialog = { content, title, save, open: true, dialog: () => { dialog.open = false; content.remove(); options.close.call(content); } };
    dialogs.push(dialog);
    return dialog;
  };
  w.rcmail.command('plugin.ai_inbox.email');
  return dialogs;
}

test('the toolbar button follows the selection and opens the panel', (t) => {
  const w = setup(t);
  w.rcmail.triggerEvent('init', {});
  w.rcmail.command('plugin.ai_inbox.email');
  assert.equal(w.requests.length, 0);
  w.list.select('6');
  const dialogs = openPanel(w);
  let request = w.requests.pop();
  assert.match(request.url, /_action=plugin\.ai_inbox\.email/);
  assert.deepEqual([request.data._uid, request.data._mbox, request.data._status], ['6', 'INBOX', 'show']);
  w.reply('plugin.ai_inbox_email', { title: 'AI Inbox', html: panel('<button data-do="unrule" data-rule="a | b">Remove</button>') }, request);
  assert.equal(dialogs.length, 1);
  assert.equal(w.doc.activeElement.value, 'track');

  w.mouse(w.q('[data-do]'), 'click');
  request = w.requests.pop();
  assert.deepEqual([request.data._status, request.data._rule, request.data._uid], ['unrule', 'a | b', '6']);
  w.reply('plugin.ai_inbox_email', { title: 'AI Inbox', html: panel() }, request);
  assert.equal(dialogs.length, 1);
  assert.equal(w.q('[data-do]'), null);

  assert.equal(dialogs[0].save(), false);
  request = w.requests.pop();
  assert.deepEqual([request.data._status, request.data._how], ['track', 'llm']);
  w.reply('plugin.ai_inbox_decided', [], request);
  assert.equal(dialogs[0].open, false);
  assert.match(w.requests.pop().url, /plugin\.ai_inbox\.refresh/); // shows the new item

  // Can be opened again
  w.rcmail.command('plugin.ai_inbox.email');
  w.reply('plugin.ai_inbox_email', { title: 'AI Inbox', html: panel() });
  assert.equal(dialogs.length, 2);
});

test('the panel says how many emails a rule matches', async (t) => {
  const w = setup(t);
  w.rcmail.triggerEvent('init', {});
  w.list.select('5');
  openPanel(w);
  w.reply('plugin.ai_inbox_email', { title: 'AI Inbox', html: panel() });
  const { Event } = w.doc.defaultView;
  const words = w.q('[name="words"]');
  const wait = () => new Promise((done) => setTimeout(done, 350));
  words.value = 'Disk ';
  words.dispatchEvent(new Event('input', { bubbles: true }));
  words.value = ' Disk  full';
  words.dispatchEvent(new Event('input', { bubbles: true }));
  assert.ok(w.q('[value="words"]').checked);
  await wait();
  assert.equal(w.requests.length, 1);
  const request = w.requests.pop();
  assert.deepEqual([request.data._status, request.data._how, request.data._words], ['count', 'words', ' Disk  full']);
  w.reply('plugin.ai_inbox_counted', { how: 'words', words: 'Disk full', text: 'Matches 2' }, request);
  assert.equal(w.q('.ai-inbox-panel-count').textContent, 'Matches 2');

  w.q('[value="sender"]').checked = true;
  w.q('[value="sender"]').dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(w.q('.ai-inbox-panel-count').textContent, '');
  w.reply('plugin.ai_inbox_counted', { how: 'words', words: 'Disk full', text: 'Matches 2' }, request); // late
  assert.equal(w.q('.ai-inbox-panel-count').textContent, '');
  w.q('[value="llm"]').checked = true;
  w.q('[value="llm"]').dispatchEvent(new Event('change', { bubbles: true }));
  await wait();
  assert.equal(w.requests.length, 0);
});

test('the toolbar button works for an email that is not in the list, and on its own page', (t) => {
  let w = setup(t);
  w.rcmail.triggerEvent('init', {});
  w.clickItem();
  w.located(3, 'Archive');
  openPanel(w);
  let { data } = w.requests.pop();
  assert.deepEqual([data._uid, data._mbox], ['3', 'Archive']);

  w = setup(t, { env: { uid: '5', action: 'show' } });
  w.widget.remove();
  w.rcmail.triggerEvent('init', {});
  openPanel(w);
  ({ data } = w.requests.pop());
  assert.deepEqual([data._uid, data._mbox], ['5', 'INBOX']);
});

test('choices can be forgotten in the preferences', (t) => {
  const w = setup(t);
  w.rcmail.task = 'settings';
  w.widget.outerHTML = `<ul class="ai-inbox-learned"><li data-id="e1"><button class="ai-inbox-forget">Forget</button></li>
    <li data-id="x2"><button class="ai-inbox-forget">Forget</button></li></ul><p class="ai-inbox-learned-none" style="display: none">Nothing yet</p>`;
  w.doc.defaultView.eval(widgetScript);
  w.rcmail.triggerEvent('init', {});
  w.q('.ai-inbox-forget').focus();
  w.mouse(w.q('.ai-inbox-forget'), 'click');
  const request = w.requests.pop();
  assert.match(request.url, /_action=plugin\.ai_inbox\.forget/);
  assert.equal(request.data._id, 'e1');
  w.reply('plugin.ai_inbox_forgotten', { id: 'e1' }, request);
  assert.equal(w.q('[data-id="e1"]'), null);
  assert.equal(w.doc.activeElement, w.q('[data-id="x2"] button'));
  assert.equal(w.q('.ai-inbox-learned-none').style.display, 'none');
  w.mouse(w.q('.ai-inbox-forget'), 'click');
  w.reply('plugin.ai_inbox_forgotten', { id: 'x2' });
  assert.equal(w.q('.ai-inbox-learned-none').style.display, '');
});
