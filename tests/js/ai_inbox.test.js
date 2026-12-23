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

  const list = new window.rcube_list_widget(window.document.getElementById('messagelist'), {});
  list.init();
  rcmail.message_list = list;
  const selected = [];
  list.addEventListener('select', (l) => selected.push(l.get_single_selection()));

  // Record only the outermost effects; jsdom can't navigate
  const opened = [];
  const record = (how) => (url) => opened.push({ how, params: new URL(url, window.location.href).searchParams });
  rcmail.location_href = record('page');
  rcmail.open_window = record('window');
  const previews = [];
  rcmail.show_message = (id, safe, preview) => previews.push([String(id), preview]);

  const requests = [];
  window.$.ajax = (options) => requests.push(options);

  window.eval(widgetScript);
  const doc = window.document;
  // The script waits for DOMContentLoaded if the document is still loading
  if (doc.readyState === 'loading') doc.dispatchEvent(new window.Event('DOMContentLoaded'));

  const q = (s) => doc.querySelector(s);
  const mouse = (el, type, clientY = 0) =>
    el.dispatchEvent(new window.MouseEvent(type, { bubbles: true, button: 0, clientY }));
  return { q, mouse, requests, doc, opened, selected, previews, widget: q('#ai-inbox-widget'), clickItem: () => mouse(q('.ai-inbox-item span'), 'click') };
}

function assertOpened(opened, how, uid, folder) {
  assert.equal(opened.length, 1);
  assert.equal(opened[0].how, how);
  assert.equal(opened[0].params.get('_action'), 'show');
  assert.equal(opened[0].params.get('_uid'), uid);
  assert.equal(opened[0].params.get('_mbox'), folder);
}

test('selects a listed message so the preview pane shows it', (t) => {
  const w = setup(t);
  w.clickItem();
  assert.deepEqual(w.selected.map(String), ['5']);
  assert.equal(w.opened.length, 0);
});

test('clicking the item of the selected message shows its preview again', (t) => {
  const w = setup(t);
  w.clickItem();
  w.clickItem();
  assert.deepEqual(w.previews, [['5', true]]);
});

test('opens a message in another folder, even if the same UID is listed here', (t) => {
  const w = setup(t, { folder: 'R&amp;-D/Bills' });
  w.clickItem();
  assert.equal(w.selected.length, 0);
  assertOpened(w.opened, 'page', '5', 'R&-D/Bills');
});

test('opens a message that is not on the current list page', (t) => {
  const w = setup(t, { uid: '99' });
  w.clickItem();
  assertOpened(w.opened, 'page', '99', 'INBOX');
});

test('opens the full message when there is no preview pane', (t) => {
  const w = setup(t, { env: { contentframe: null } });
  w.clickItem();
  assertOpened(w.opened, 'page', '5', 'INBOX');
});

test('respects the "open message in a new window" preference', (t) => {
  const w = setup(t, { uid: '99', env: { message_extwin: 1 } });
  w.clickItem();
  assertOpened(w.opened, 'window', '99', 'INBOX');
});

test('items without a source email are not clickable', (t) => {
  const w = setup(t, { uid: null });
  w.clickItem();
  assert.equal(w.opened.length + w.selected.length, 0);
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
  // The shape Roundcube's JSON output gives to $output->command('plugin...')
  const reply = (status) => w.requests.pop().success({
    action: 'plugin.ai_inbox.update', callbacks: [['plugin.ai_inbox_updated', { id: 7, status }]],
  });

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
