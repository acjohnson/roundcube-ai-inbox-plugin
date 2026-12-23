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

function setup(t, { env = {}, uid = '5', folder = 'INBOX', listed = ['5', '6'] } = {}) {
  const dom = new JSDOM(`<!DOCTYPE html><body>
    <div id="messagelist-content"><table id="messagelist"><thead><tr><th>Subject</th></tr></thead><tbody>
      ${listed.map((id) => `<tr id="rcmrow${id}"><td class="subject">m</td></tr>`).join('')}
    </tbody></table></div>
    <div id="ai-inbox-widget"><div class="ai-inbox-resize-handle"></div>
      <div class="ai-inbox-header"></div>
      <div class="ai-inbox-body"><ul>
        <li class="ai-inbox-item" ${uid ? `data-uid="${uid}"` : ''} data-id="7" data-folder="${folder}"><span>Task</span>
          <button class="ai-inbox-action" data-status="completed">Done</button>
          <button class="ai-inbox-action" data-status="cancelled">Dismiss</button>
          <button class="ai-inbox-action" data-status="active">Undo</button></li>
      </ul></div>
    </div></body>`, { runScripts: 'outside-only', url: 'https://mail.example.com/?_task=mail' });
  t.after(() => dom.window.close());

  const { window } = dom;
  window.focus = () => {}; // not implemented by jsdom
  scripts.forEach((s) => window.eval(s));
  const rcmail = window.eval('window.rcmail = new rcube_webmail(); rcmail');
  Object.assign(rcmail.env, {
    task: 'mail', comm_path: './?_task=mail', mailbox: 'INBOX', contentframe: 'messagecontframe', messages: {},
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

  window.eval(widgetScript);
  const doc = window.document;
  // The script waits for DOMContentLoaded if the document is still loading
  if (doc.readyState === 'loading') doc.dispatchEvent(new window.Event('DOMContentLoaded'));

  const q = (s) => doc.querySelector(s);
  const mouse = (el, type, clientY = 0) =>
    el.dispatchEvent(new window.MouseEvent(type, { bubbles: true, button: 0, clientY }));
  return { q, mouse, requests, reply, located, rcmail, list, doc, opened, selected, widget: q('#ai-inbox-widget'), clickItem: () => mouse(q('.ai-inbox-item span'), 'click') };
}

function assertOpened(opened, how, uid, folder) {
  assert.equal(opened.length, 1);
  assert.equal(opened[0].how, how);
  assert.equal(opened[0].params.get('_action'), how === 'preview' ? 'preview' : 'show');
  assert.equal(opened[0].params.get('_uid'), uid);
  assert.equal(opened[0].params.get('_mbox'), folder);
}

test('selects a listed message so the preview pane shows it', (t) => {
  const w = setup(t);
  w.clickItem();
  assert.deepEqual(w.selected, ['5']);
  assert.equal(w.opened.length + w.requests.length, 0);
});

test('clicking the item of the selected message shows its preview again', (t) => {
  const w = setup(t);
  w.clickItem();
  w.clickItem();
  assertOpened(w.opened, 'preview', '5', 'INBOX');
});

test('selects a message in a list that spans folders', (t) => {
  const w = setup(t, { env: { multifolder_listing: true }, listed: ['5-Archive', '5-INBOX'] });
  w.clickItem();
  assert.deepEqual(w.selected, ['5-INBOX']);
});

for (const [name, options, folder] of [
  ['in another folder, even if the same UID is listed here', { folder: 'R&amp;-D/Bills' }, 'R&-D/Bills'],
  ['that is not on the current list page', { listed: ['6'] }, 'INBOX'],
]) {
  test(`previews a message ${name}`, (t) => {
    const w = setup(t, options);
    w.clickItem();
    const request = w.requests[0];
    assert.equal(request.type, 'POST');
    assert.match(request.url, /_action=plugin\.ai_inbox\.locate/);
    assert.equal(request.data._id, '7');
    assert.equal(w.opened.length, 0);

    w.located(5, folder);
    assertOpened(w.opened, 'preview', '5', folder);
    assert.equal(w.selected.length, 0);
  });
}

test('previews a moved message where it is now, and selects it if that is listed', (t) => {
  const w = setup(t, { uid: '99' });
  w.clickItem();
  w.located(3, 'Archive');
  assertOpened(w.opened, 'preview', '3', 'Archive');

  w.clickItem();
  w.located(6, 'INBOX');
  assert.deepEqual(w.selected, ['6']);
  // Its new place is remembered
  w.list.clear_selection();
  w.clickItem();
  assert.equal(w.requests.length, 0);
});

test('only the last clicked item opens', (t) => {
  const w = setup(t, { uid: '99' });
  w.clickItem();
  const late = w.requests.pop();
  w.q('.ai-inbox-item').setAttribute('data-uid', '5');
  w.clickItem();
  w.located(3, 'Archive', late);
  assert.deepEqual(w.selected, ['5']);
  assert.equal(w.opened.length, 0);
});

test('the toolbar acts on the previewed message, never on the one selected before', (t) => {
  const w = setup(t, { uid: '99' });
  const enabled = () => ['reply', 'open', 'delete', 'move', 'forward'].filter((c) => w.rcmail.commands[c]);
  w.list.select('6');
  assert.equal(w.rcmail.get_single_uid(), '6');

  w.clickItem();
  w.located(3, 'Archive');
  assert.deepEqual(Array.from(w.list.get_selection()), []);
  assert.deepEqual(enabled(), ['reply', 'open']);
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
  w.mouse(handle, 'mousedown', 500);
  w.mouse(handle, 'mousemove', 400);
  assert.equal(body.style.height, '400px');
  w.mouse(handle, 'mousemove', -1000);
  assert.equal(body.style.height, '600px');
  w.mouse(handle, 'mousemove', 2000);
  assert.equal(body.style.height, '50px');
  w.mouse(handle, 'mouseup', 2000);
  w.mouse(handle, 'mousemove', 500);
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
  const reply = (status) => w.reply('plugin.ai_inbox_updated', { id: 7, status });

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
