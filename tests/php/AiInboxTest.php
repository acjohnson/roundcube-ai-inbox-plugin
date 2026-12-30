<?php

use PHPUnit\Framework\TestCase;

class AiInboxTest extends TestCase
{
    const PAGE = '<div id="folderlist-content"><div>folders</div></div><footer></footer>';
    const ALICE = 1;
    const BOB = 2;

    private $db;
    private $file;

    protected function setUp(): void
    {
        // Create the file up front: Roundcube fills an empty one with its own schema
        $this->file = tempnam(sys_get_temp_dir(), 'ai_inbox');
        (new PDO('sqlite:' . $this->file))->exec('CREATE TABLE placeholder (id INTEGER)');

        $this->db = rcube_db::factory('sqlite:///' . $this->file);
        rcube::get_instance()->db = $this->db;
        $this->exec('CREATE TABLE users (user_id INTEGER PRIMARY KEY, preferences TEXT, language TEXT)');
        $this->exec('INSERT INTO users (user_id, preferences) VALUES (1, ?), (2, ?)', serialize(['skin' => 'elastic']), '');
        $this->createTables(true);
        $_SESSION['language'] = 'en_US';
        $this->login(self::ALICE, 'alice@example.com');
        $this->configure(null);
        rcube::get_instance()->config->set('timezone', 'UTC');
    }

    protected function tearDown(): void
    {
        rcube::get_instance()->db = $this->db = null;
        rcube::get_instance()->storage = null;
        $_POST = $_GET = $_SESSION = [];
        array_map('unlink', glob($this->file . '*'));
    }

    private function createTables($with_user_id)
    {
        $owner = $with_user_id ? 'user_id INTEGER,' : '';
        $this->exec('DROP TABLE IF EXISTS ai_inbox_items');
        $this->exec('DROP TABLE IF EXISTS ai_inbox_runs');
        $this->exec('DROP TABLE IF EXISTS ai_inbox_emails');
        $this->exec("CREATE TABLE ai_inbox_emails (id INTEGER PRIMARY KEY, $owner uid TEXT, folder TEXT,
            subject TEXT, sender TEXT, date TEXT)");
        $this->exec("CREATE TABLE ai_inbox_items (id INTEGER PRIMARY KEY, $owner title TEXT, description TEXT,
            due_bucket TEXT, status TEXT DEFAULT 'active', source_uid TEXT, source_folder TEXT,
            source_subject TEXT, due_date TEXT, updated_at TEXT DEFAULT '2026-01-01 00:00:00')");
        $this->exec("CREATE TABLE ai_inbox_runs (id INTEGER PRIMARY KEY, $owner started_at TEXT,
            finished_at TEXT, emails_processed INTEGER, error TEXT)");
    }

    private function exec($sql, ...$params)
    {
        $this->assertNotFalse($this->db->query($sql, ...$params), "Test setup query failed: $sql");
    }

    private function insert($table, array $row)
    {
        $marks = implode(', ', array_fill(0, count($row), '?'));
        $this->exec("INSERT INTO $table (" . implode(', ', array_keys($row)) . ") VALUES ($marks)", ...array_values($row));
    }

    private function item(array $row = [])
    {
        $this->insert('ai_inbox_items', $row + ['user_id' => self::ALICE, 'title' => 'Task', 'due_bucket' => 'today']);
    }

    private function finishedRun(array $row = [])
    {
        $this->insert('ai_inbox_runs', $row + [
            'user_id' => self::ALICE,
            'started_at' => '2026-01-01 00:00:00',
            'finished_at' => gmdate('Y-m-d H:i:s', time() - 7230),
        ]);
    }

    private function login($id, $username)
    {
        $prefs = $this->db->fetch_assoc($this->db->query('SELECT preferences FROM users WHERE user_id = ?', $id))['preferences'];
        rcube::get_instance()->user = new rcube_user($id, ['user_id' => $id, 'preferences' => $prefs, 'username' => $username, 'mail_host' => 'localhost', 'language' => 'en_US']);
    }

    private function configure($single_user)
    {
        rcube::get_instance()->config->set('ai_inbox_single_user', $single_user);
    }

    private function plugin()
    {
        $plugin = new ai_inbox(rcube_plugin_api::get_instance());
        // What add_texts() does, but it needs the plugin in Roundcube's own plugins directory
        $texts = rcube::read_localization_file(dirname(__DIR__, 2) . '/localization/en_US.inc');
        foreach ($texts as $name => $text) {
            $texts["ai_inbox.$name"] = $text;
            unset($texts[$name]);
        }
        rcube::get_instance()->load_language(null, $texts);
        return $plugin;
    }

    private function render($content = self::PAGE, $template = 'mail')
    {
        return $this->plugin()->render_page(['template' => $template, 'content' => $content, 'write' => true])['content'];
    }

    // --- Who sees what

    public function test_users_see_only_their_own_items()
    {
        $this->item(['title' => 'Alice task']);
        $this->item(['title' => 'Bob task', 'user_id' => self::BOB]);
        $this->item(['title' => 'Unowned task', 'user_id' => null]);

        $html = $this->render();
        $this->assertStringContainsString('Alice task', $html);
        $this->assertStringNotContainsString('Bob task', $html);
        $this->assertStringNotContainsString('Unowned task', $html);

        $this->login(self::BOB, 'bob@example.com');
        $html = $this->render();
        $this->assertStringContainsString('Bob task', $html);
        $this->assertStringNotContainsString('Alice task', $html);
    }

    public function test_run_status_is_per_user()
    {
        $this->finishedRun(['user_id' => self::BOB, 'error' => 'boom']);
        $this->assertStringNotContainsString('Last update failed', $this->render());
    }

    public function test_tables_without_user_id_show_an_error_not_the_items()
    {
        $this->createTables(false);
        $this->insert('ai_inbox_items', ['title' => 'Private task', 'due_bucket' => 'today']);

        $html = $this->render();
        $this->assertStringContainsString('Could not load action items', $html);
        $this->assertStringNotContainsString('Private task', $html);
    }

    public function test_single_user_mode_works_without_user_id_and_hides_widget_from_others()
    {
        $this->createTables(false);
        $this->insert('ai_inbox_items', ['title' => 'Alice task', 'due_bucket' => 'today']);
        $this->configure('alice@example.com');
        $this->assertStringContainsString('Alice task', $this->render());

        $this->login(self::BOB, 'bob@example.com');
        $this->assertSame(self::PAGE, $this->render());
    }

    // --- Items

    public function test_items_are_grouped_in_order()
    {
        foreach (['other', 'this_week', 'tomorrow', 'today'] as $bucket) {
            $this->item(['due_bucket' => $bucket, 'title' => "Item $bucket"]);
        }
        $this->assertMatchesRegularExpression(
            '/Today<.*Item today.*Tomorrow<.*Item tomorrow.*This Week<.*Item this_week.*Other<.*Item other/s',
            $this->render()
        );
    }

    /**
     * @dataProvider unknownBuckets
     */
    public function test_unknown_bucket_is_shown_under_other($bucket)
    {
        $this->item(['due_bucket' => $bucket, 'title' => 'Odd one']);
        $this->assertMatchesRegularExpression('/Other<.*Odd one/s', $this->render());
    }

    public function unknownBuckets()
    {
        return [['next_week'], ['Today'], [''], [null]];
    }

    public function test_only_active_items_are_shown()
    {
        $this->item(['title' => 'Finished', 'status' => 'completed']);
        $this->item(['title' => 'Dropped', 'status' => 'cancelled']);
        $html = $this->render();
        $this->assertStringNotContainsString('Finished', $html);
        $this->assertStringNotContainsString('Dropped', $html);
    }

    public function test_email_content_is_escaped()
    {
        $xss = '<img src=x onerror="alert(1)">';
        $this->item([
            'title' => $xss, 'description' => $xss, 'source_subject' => $xss,
            'source_uid' => '"><script>', 'source_folder' => '"><script>',
        ]);
        $html = $this->render();
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onerror="', $html);
        // Three texts, and the title again in the label of each button
        $this->assertSame(10, substr_count($html, '&lt;img'));
    }

    // --- Due dates

    private function dueIn($days, $tz = 'UTC')
    {
        return (new DateTime("$days days", new DateTimeZone($tz)))->format('Y-m-d');
    }

    /**
     * @dataProvider dueDates
     */
    public function test_due_date_decides_the_group_over_a_stale_bucket($days, $label)
    {
        $this->item(['title' => 'Dated', 'due_date' => $this->dueIn($days), 'due_bucket' => 'stale']);
        $html = $this->render();
        $this->assertSame(1, substr_count($html, 'ai-inbox-section-title'));
        $this->assertStringContainsString(">$label</div>", $html);
    }

    public function dueDates()
    {
        return [
            [-400, 'Overdue'], [-1, 'Overdue'], [0, 'Today'], [1, 'Tomorrow'],
            [2, 'This Week'], [7, 'This Week'], [8, 'Other'],
        ];
    }

    /**
     * These two zones are 25 hours apart, so their dates always differ.
     */
    public function test_today_follows_the_users_timezone()
    {
        $this->item(['due_date' => $this->dueIn(0, 'Pacific/Kiritimati')]);
        rcube::get_instance()->config->set('timezone', 'Pacific/Kiritimati');
        $this->assertStringContainsString('>Today</div>', $this->render());
        rcube::get_instance()->config->set('timezone', 'Pacific/Pago_Pago');
        $this->assertStringNotContainsString('>Today</div>', $this->render());
    }

    /**
     * @dataProvider invalidDates
     */
    public function test_without_a_valid_date_the_bucket_is_used($date)
    {
        $this->item(['due_date' => $date, 'due_bucket' => 'tomorrow']);
        $this->assertStringContainsString('>Tomorrow</div>', $this->render());
    }

    public function invalidDates()
    {
        return [[null], [''], ['0000-00-00'], ['2026-02-31'], ['soon']];
    }

    public function test_works_with_a_worker_that_has_no_due_date_column()
    {
        $this->exec('ALTER TABLE ai_inbox_items RENAME TO old_items');
        $this->exec('CREATE TABLE ai_inbox_items AS SELECT id, user_id, title, description, due_bucket, status,
            source_uid, source_folder, source_subject, updated_at FROM old_items');
        $this->item(['title' => 'Undated', 'status' => 'active']);
        $this->assertMatchesRegularExpression('/Today<.*Undated/s', $this->render());
    }

    public function test_items_are_sorted_by_due_date_with_undated_last()
    {
        $this->item(['title' => 'Undated', 'due_bucket' => 'this_week']);
        $this->item(['title' => 'Later', 'due_date' => $this->dueIn(5)]);
        $this->item(['title' => 'Sooner', 'due_date' => $this->dueIn(3)]);
        $this->assertMatchesRegularExpression('/Sooner.*Later.*Undated/s', $this->render());
    }

    public function test_due_date_uses_the_users_date_format()
    {
        rcube::get_instance()->config->set('date_format', 'd.m.Y');
        $this->item(['due_date' => '2020-03-09']);
        $this->assertStringContainsString('Due 09.03.2020', $this->render());
    }

    public function test_timezone_is_saved_for_the_worker_and_other_preferences_kept()
    {
        $saved = function ($id) {
            return $this->db->fetch_assoc($this->db->query('SELECT preferences FROM users WHERE user_id = ?', $id))['preferences'];
        };
        foreach (['America/Chicago', 'Europe/Berlin'] as $timezone) {
            rcube::get_instance()->config->set('timezone', $timezone);
            $this->render();
            $this->assertEquals(['skin' => 'elastic', 'ai_inbox_timezone' => $timezone], unserialize($saved(self::ALICE)));
        }
        $this->assertSame('', $saved(self::BOB));

        // Nothing is written while the timezone stays the same
        $this->login(self::ALICE, 'alice@example.com');
        $this->exec('UPDATE users SET language = ?', 'marker');
        $this->render();
        $this->assertSame('marker', $this->db->fetch_assoc($this->db->query('SELECT language FROM users WHERE user_id = 1'))['language']);
    }

    // --- Done, dismiss, undo

    private function update($id, $status, $method = 'POST')
    {
        return $this->request('update_item', ['_id' => (string) $id, '_status' => $status], $method);
    }

    private function request($handler, $params, $method = 'POST')
    {
        $GLOBALS['_' . $method] = $params;
        $output = new class {
            public $sent = [];
            public function command(...$args) { $this->sent[] = $args; }
            public function show_message($message, $type) { $this->sent[] = [$type]; }
            public function get_charset() { return RCUBE_CHARSET; }
            public function send() { $this->sent[] = ['send']; }
        };
        $rcube = rcube::get_instance();
        $rcube->output = $output;
        $this->plugin()->$handler([]);
        $rcube->output = null;
        $_POST = $_GET = [];
        return $output->sent;
    }

    private function status($id)
    {
        return $this->db->fetch_assoc($this->db->query('SELECT status FROM ai_inbox_items WHERE id = ?', $id))['status'];
    }

    /**
     * @dataProvider resolutions
     */
    public function test_item_can_be_resolved_and_restored($status)
    {
        $this->item(['id' => 7, 'title' => 'Mine']);
        $this->item(['id' => 8, 'title' => 'Untouched']);

        $sent = $this->update(7, $status);
        $this->assertSame([['plugin.ai_inbox_updated', ['id' => 7, 'status' => $status, 'note' => '']], ['send']], $sent);
        $this->assertSame($status, $this->status(7));
        $this->assertSame('active', $this->status(8));
        $this->assertStringNotContainsString('Mine', $this->render());

        $this->update(7, 'active');
        $this->assertStringContainsString('Mine', $this->render());
    }

    public function resolutions()
    {
        return [['completed'], ['cancelled']];
    }

    public function test_repeating_an_update_is_not_an_error()
    {
        $this->item(['id' => 7]);
        $this->update(7, 'completed');
        $this->assertSame('plugin.ai_inbox_updated', $this->update(7, 'completed')[0][0]);
    }

    public function test_another_users_item_cannot_be_changed()
    {
        $this->item(['id' => 7, 'user_id' => self::BOB]);
        $this->item(['id' => 8, 'user_id' => null]);
        $this->assertSame([['error'], ['send']], $this->update(7, 'completed'));
        $this->assertSame([['error'], ['send']], $this->update(8, 'completed'));
        $this->assertSame('active', $this->status(7));
        $this->assertSame('active', $this->status(8));
    }

    public function test_single_user_mode_only_lets_that_user_change_items()
    {
        $this->item(['id' => 7, 'user_id' => null]);
        $this->configure('alice@example.com');
        $this->login(self::BOB, 'bob@example.com');
        $this->assertSame([['error'], ['send']], $this->update(7, 'completed'));
        $this->assertSame('active', $this->status(7));

        $this->login(self::ALICE, 'alice@example.com');
        $this->update(7, 'completed');
        $this->assertSame('completed', $this->status(7));
    }

    public function test_invalid_requests_change_nothing()
    {
        $this->item(['id' => 7]);
        $this->assertSame([['error'], ['send']], $this->update(7, 'bogus'));
        $this->assertSame([['error'], ['send']], $this->update(99, 'completed'));
        // Roundcube's CSRF check doesn't cover GET
        $this->assertSame([['error'], ['send']], $this->update(7, 'completed', 'GET'));
        $this->assertSame('active', $this->status(7));
    }

    // --- Snooze

    private function snooze($id, $until)
    {
        return $this->request('update_item', ['_id' => (string) $id, '_status' => 'snoozed', '_until' => $until]);
    }

    public function test_a_snoozed_item_is_hidden_until_its_date_and_says_so()
    {
        rcube::get_instance()->config->set('date_format', 'd.m.Y');
        $this->item(['id' => 7, 'title' => 'Sleepy']);
        $this->item(['id' => 8, 'title' => 'Awake']);
        $until = $this->dueIn(3);
        $note = 'Snoozed until ' . date('d.m.Y', strtotime($until));
        $this->assertSame(['id' => 7, 'status' => 'snoozed', 'note' => $note], $this->snooze(7, $until)[0][1]);

        // The worker must still see it as an open item
        $this->assertSame('active', $this->status(7));
        $this->login(self::ALICE, 'alice@example.com'); // read the saved preferences
        $html = $this->render();
        $this->assertStringNotContainsString('Sleepy', $html);
        $this->assertStringContainsString('Awake', $html);
        $this->assertStringContainsString('>Show 1 snoozed</button>', $html);

        // In place with Undo while the page stays open, or in its own section on request
        $this->assertMatchesRegularExpression("/>Today<.*resolved\" data-id=\"7\".*$note/s", $this->refresh(['_ai_inbox_keep' => '7']));
        $html = $this->refresh(['_ai_inbox_snoozed' => '1']);
        $this->assertMatchesRegularExpression("/>Snoozed<.*Sleepy.*$note/s", $html);
        $this->assertStringNotContainsString('Show 1 snoozed', $html);

        $this->update(7, 'active');
        $this->login(self::ALICE, 'alice@example.com');
        $this->assertStringContainsString('Sleepy', $this->render());
        $this->assertArrayNotHasKey('ai_inbox_snoozed', rcube::get_instance()->user->get_prefs());
    }

    public function test_a_snoozed_item_returns_on_its_date()
    {
        $this->item(['id' => 7, 'title' => 'Sleepy']);
        rcube::get_instance()->user->save_prefs(['ai_inbox_snoozed' => [7 => $this->dueIn(0), 8 => $this->dueIn(-2)]], true);
        $html = $this->render();
        $this->assertStringContainsString('Sleepy', $html);
        $this->assertStringNotContainsString('ai-inbox-item resolved', $html);

        // Past ones are dropped from the preferences
        $this->item(['id' => 9]);
        $this->snooze(9, $this->dueIn(1));
        $this->assertSame([9 => $this->dueIn(1)], rcube::get_instance()->user->get_prefs()['ai_inbox_snoozed']);
    }

    public function test_snooze_choices_start_hidden()
    {
        $this->item();
        $html = $this->render();
        $this->assertMatchesRegularExpression('/<div class="ai-inbox-item-snooze" hidden/', $html);
        $this->assertSame(2, substr_count($html, 'min="' . $this->dueIn(1)) + substr_count($html, 'data-until="' . $this->dueIn(7)));
    }

    public function test_an_invalid_snooze_changes_nothing()
    {
        $this->item(['id' => 7]);
        $this->item(['id' => 8, 'user_id' => self::BOB]);
        foreach ([[7, ''], [7, 'soon'], [7, $this->dueIn(0)], [7, '2099-02-31'], [8, $this->dueIn(2)], [99, $this->dueIn(2)]] as [$id, $until]) {
            $this->assertSame([['error'], ['send']], $this->snooze($id, $until));
        }
        $this->assertArrayNotHasKey('ai_inbox_snoozed', rcube::get_instance()->user->get_prefs());
    }

    // --- Emails to review, skipped emails and preferences

    /** What an up-to-date worker's tables have */
    private function addTriage()
    {
        foreach (['decision TEXT', 'reason TEXT', 'priority TEXT', 'user_decision TEXT', 'processed_at TEXT'] as $column) {
            $this->exec("ALTER TABLE ai_inbox_emails ADD COLUMN $column");
        }
        $this->exec('ALTER TABLE ai_inbox_items ADD COLUMN priority TEXT');
    }

    private function triaged($id, array $row = [])
    {
        $this->insert('ai_inbox_emails', $row + ['id' => $id, 'user_id' => self::ALICE, 'uid' => (string) (100 + $id), 'folder' => 'Alerts',
            'subject' => "Mail $id", 'sender' => "Grafana <Alerts@example.com>", 'decision' => 'review', 'reason' => 'Not sure',
            'processed_at' => gmdate('Y-m-d H:i:s')]);
    }

    private function decideOn($id, $status)
    {
        $sent = $this->update($id, $status);
        $this->login(self::ALICE, 'alice@example.com'); // read the saved preferences
        return $sent[0][0] === 'error' ? 'error' : $sent[0][1];
    }

    private function decision($id)
    {
        return $this->db->fetch_assoc($this->db->query('SELECT user_decision FROM ai_inbox_emails WHERE id = ?', $id))['user_decision'];
    }

    private function settings()
    {
        return rcube::get_instance()->user->get_prefs()['ai_inbox_settings'] ?? null;
    }

    public function test_emails_are_counted_and_listed_on_request()
    {
        $this->addTriage();
        $this->triaged(1, ['reason' => '<b>Unsure</b>']);
        $this->triaged(2, ['decision' => 'skip']);
        $this->triaged(3, ['decision' => 'skip', 'processed_at' => '2020-01-01 00:00:00']);
        $this->triaged(4, ['decision' => 'track']);
        $this->triaged(5, ['user_id' => self::BOB]);
        $this->triaged(6, ['decision' => null]);
        $this->triaged(7, ['user_decision' => 'skip']);

        $html = $this->render();
        $this->assertStringContainsString('>Needs review (1)</button>', $html);
        $this->assertStringContainsString('>Skipped emails (2)</button>', $html);
        $this->assertStringNotContainsString('Mail', $html);

        $html = $this->refresh(['_ai_inbox_review' => '1']);
        $this->assertSame(1, substr_count($html, '<li'));
        $this->assertMatchesRegularExpression('/data-id="e1".*Mail 1.*&lt;b&gt;Unsure&lt;\/b&gt;/s', $html);
        $html = $this->refresh(['_ai_inbox_skipped' => '1']);
        $this->assertMatchesRegularExpression('/data-id="e7".*data-id="e2"/s', $html);
        $this->assertSame(2, substr_count($html, '<li'));

        $this->exec("UPDATE ai_inbox_emails SET priority = 'high' WHERE id = 2");
        $html = $this->refresh(['_ai_inbox_skipped' => '1']);
        $this->assertMatchesRegularExpression('/data-id="e2".*>High priority<.*data-id="e7"/s', $html);
    }

    public function test_skipped_emails_can_be_cleared_and_undo_brings_them_back()
    {
        $this->addTriage();
        $clear = function ($status, $last = '') {
            $sent = $this->request('update_item', ['_id' => 'skipped', '_status' => $status, '_until' => $last]);
            $this->login(self::ALICE, 'alice@example.com'); // read the saved preferences
            return $sent[0][0] === 'error' ? 'error' : $sent[0][1];
        };
        $this->triaged(1, ['decision' => 'skip']);
        $this->triaged(2, ['decision' => 'skip']);
        $this->triaged(3); // to review
        $this->assertStringNotContainsString('Clear list', $this->render());
        $this->assertStringContainsString('data-status="cleared" data-until="2"', $this->refresh(['_ai_inbox_skipped' => '1']));

        $this->triaged(4, ['decision' => 'skip']); // since the list was shown
        $this->assertSame(['id' => 'skipped', 'status' => 'cleared', 'note' => 'Skipped emails cleared'], $clear('cleared', '2'));
        $html = $this->refresh(['_ai_inbox_keep' => 'skipped']);
        $this->assertStringContainsString('>Skipped emails (1)</button>', $html);
        $this->assertStringContainsString('>Needs review (1)</button>', $html);
        $this->assertMatchesRegularExpression('/class="ai-inbox-item resolved" data-id="skipped".*Skipped emails cleared.*Undo/s', $html);
        $this->assertStringNotContainsString('Skipped emails cleared', $this->render());
        $html = $this->refresh(['_ai_inbox_skipped' => '1']);
        $this->assertStringContainsString('Mail 4', $html);
        $this->assertStringNotContainsString('Mail 2', $html);
        $this->assertSame('skip', $this->db->fetch_assoc($this->db->query('SELECT decision FROM ai_inbox_emails WHERE id = 2'))['decision']);

        // Clearing again leaves nothing but Undo, which goes one step back
        $this->assertSame('error', $clear('cleared', '2'));
        $this->assertSame('error', $clear('cleared', 'x'));
        $clear('cleared', '4');
        $this->assertStringNotContainsString('Skipped emails (', $this->render());
        $this->assertStringContainsString('Skipped emails cleared', $this->refresh(['_ai_inbox_keep' => 'skipped']));
        $this->assertSame(['id' => 'skipped', 'status' => 'active', 'note' => ''], $clear('active'));
        $this->assertStringContainsString('>Skipped emails (1)</button>', $this->refresh(['_ai_inbox_keep' => 'skipped']));
        $this->assertSame('error', $clear('active'));

        // Each user has their own
        $this->triaged(5, ['decision' => 'skip', 'user_id' => self::BOB]);
        $clear('cleared', '9');
        $this->login(self::BOB, 'bob@example.com');
        $this->assertStringContainsString('>Skipped emails (1)</button>', $this->render());
        $this->configure('alice@example.com');
        $this->assertSame('error', $clear('cleared', '10'));
    }

    public function test_long_lists_of_emails_can_be_shown_in_full()
    {
        $this->addTriage();
        foreach (['review' => 0, 'skipped' => 100] as $group => $start) {
            for ($i = 1; $i <= 53; $i++) {
                $this->triaged($start + $i, ['decision' => $group === 'review' ? 'review' : 'skip']);
            }
            $html = $this->refresh(["_ai_inbox_$group" => '1']);
            $this->assertSame(50, substr_count($html, '<li'));
            $this->assertStringContainsString('data-show="' . $group . 'all">Show 3 more</button>', $html);
            // One just decided on is listed, but not part of the number
            $this->exec("UPDATE ai_inbox_emails SET user_decision = 'track' WHERE id = ?", $start + 53);
            $html = $this->refresh(["_ai_inbox_$group" => '1', '_ai_inbox_keep' => 'e' . ($start + 53)]);
            $this->assertStringContainsString('>Show 3 more</button>', $html);
            $html = $this->refresh(["_ai_inbox_$group" => '1', "_ai_inbox_{$group}all" => '1', '_ai_inbox_keep' => 'e' . ($start + 53)]);
            $this->assertSame(53, substr_count($html, '<li'));
            $this->assertStringNotContainsString('more</button>', $html);
        }
    }

    public function test_tracking_an_email_adds_an_item_and_undo_removes_it()
    {
        $this->addTriage();
        $this->triaged(1, ['priority' => 'high']);
        $this->assertSame(['id' => 'e1', 'status' => 'track', 'note' => 'Added to your items. The LLM will learn from this.'], $this->decideOn('e1', 'track'));
        $this->assertSame('track', $this->decision(1));
        $item = $this->db->fetch_assoc($this->db->query('SELECT * FROM ai_inbox_items'));
        $this->assertSame(
            ['1', 'Mail 1', 'active', '101', 'Alerts', 'high'],
            [(string) $item['user_id'], $item['title'], $item['status'], $item['source_uid'], $item['source_folder'], $item['priority']]
        );

        $html = $this->refresh(['_ai_inbox_review' => '1', '_ai_inbox_keep' => 'e1']);
        $this->assertStringContainsString('>Needs review (0)</button>', $html);
        $this->assertStringContainsString('resolved" data-id="e1" data-uid="101" data-state="track"', $html);

        $this->decideOn('e1', 'active');
        $this->assertNull($this->decision(1));
        $this->assertSame('cancelled', $this->status($item['id']));
        // Tracking again reuses the item
        $this->decideOn('e1', 'track');
        $this->assertSame('active', $this->status($item['id']));
    }

    public function test_a_sender_rule_follows_a_decision_and_undo_restores_the_old_one()
    {
        $this->addTriage();
        $this->triaged(1);
        rcube::get_instance()->user->save_prefs(['ai_inbox_settings' => ['ci' => 'none', 'never' => ['x', 'alerts@example.com']]], true);
        $this->assertSame('error', $this->decideOn('e1', 'always'));

        $this->decideOn('e1', 'track');
        $this->assertSame('Always tracking alerts@example.com', $this->decideOn('e1', 'always')['note']);
        $this->assertSame(['ci' => 'none', 'never' => ['x'], 'always' => ['alerts@example.com']], $this->settings());
        $this->assertStringContainsString('data-state="always"', $this->refresh(['_ai_inbox_review' => '1', '_ai_inbox_keep' => 'e1']));
        $this->assertSame('error', $this->decideOn('e1', 'never'));

        $this->decideOn('e1', 'active');
        $this->assertSame(['ci' => 'none', 'never' => ['x', 'alerts@example.com'], 'always' => []], $this->settings());
    }

    public function test_dismissing_can_teach_and_undo_unteaches()
    {
        $this->addTriage();
        $this->triaged(1, ['decision' => 'track']);
        $this->item(['id' => 7, 'source_uid' => '101', 'source_folder' => 'Alerts']);
        $this->decideOn('7', 'cancelled');
        $this->assertNull($this->decision(1));
        $this->assertSame(7, $this->decideOn('7', 'unlike')['id']);
        $this->assertSame('skip', $this->decision(1));
        $this->assertSame('cancelled', $this->status(7));
        $this->assertStringContainsString('data-state="unlike"', $this->refresh(['_ai_inbox_keep' => '7']));
        $this->decideOn('7', 'active');
        $this->assertNull($this->decision(1));
        $this->assertSame('active', $this->status(7));
    }

    public function test_dismiss_is_always_the_third_button()
    {
        $this->addTriage();
        $this->triaged(1);
        $this->item();
        foreach ([$this->render(), $this->refresh(['_ai_inbox_review' => '1'])] as $html) {
            preg_match_all('/ai-inbox-item-actions">(.*?)<\/div>/s', $html, $lists);
            $this->assertNotEmpty($lists[1]);
            foreach ($lists[1] as $list) {
                preg_match_all('/>([^<]+)<\/button>/', $list, $names);
                $this->assertSame('Dismiss', $names[1][2]);
            }
        }
        $this->assertCount(2, $lists[1]);
    }

    public function test_dismissing_an_email_teaches_nothing()
    {
        $this->addTriage();
        $this->triaged(1);
        $this->triaged(2, ['decision' => 'skip']);
        $this->assertSame('error', $this->decideOn('e2', 'dismiss')); // only offered under Needs review
        $this->assertStringContainsString('Dismissed', $this->decideOn('e1', 'dismiss')['note']);
        $this->assertSame('dismiss', $this->decision(1));
        $this->assertSame([], $this->items());
        $this->assertSame([], $this->learned());
        $html = $this->render();
        $this->assertStringNotContainsString('Needs review', $html);
        $this->assertStringContainsString('Skipped emails (1)', $html);

        $this->mail(['Alerts' => [101 => $this->alert()]]);
        $html = $this->panel('show');
        $this->assertStringContainsString('you dismissed it', $html);
        $this->assertStringNotContainsString('data-do="forget"', $html);

        $this->decideOn('e1', 'active');
        $this->assertNull($this->decision(1));
        $this->assertStringContainsString('Needs review (1)', $this->render());
    }

    public function test_another_users_email_cannot_be_decided_on()
    {
        $this->addTriage();
        $this->triaged(1, ['user_id' => self::BOB]);
        foreach (['track', 'skip', 'active', 'always', 'completed'] as $status) {
            $this->assertSame('error', $this->decideOn('e1', $status));
        }
        $this->assertNull($this->decision(1));
        $this->assertStringNotContainsString('<li', $this->refresh(['_ai_inbox_keep' => 'e1', '_ai_inbox_review' => '1']));
        $this->assertSame('error', $this->locate('e1'));
    }

    public function test_a_listed_email_can_be_located()
    {
        $this->addTriage();
        $this->triaged(1);
        $this->mail(['Alerts' => [101 => $this->email()]]);
        $this->assertSame([101, 'Alerts'], $this->locate('e1'));
    }

    public function test_high_priority_items_come_first_in_their_group()
    {
        $this->addTriage();
        $this->item(['title' => 'Later', 'due_date' => $this->dueIn(5), 'priority' => 'high']);
        $this->item(['title' => 'Sooner', 'due_date' => $this->dueIn(3), 'priority' => 'normal']);
        $this->item(['title' => 'Undated', 'due_bucket' => 'other', 'priority' => 'high']);
        $this->item(['title' => 'Dull', 'due_bucket' => 'today', 'priority' => null]);
        $html = $this->render();
        $this->assertMatchesRegularExpression('/>Today<.*Undated.*Dull.*>This Week<.*Later.*Sooner/s', $html);
        $this->assertSame(2, substr_count($html, '>High priority<'));
    }

    public function test_an_older_worker_has_neither_emails_nor_preferences()
    {
        $this->processedEmail();
        $html = $this->refresh(['_ai_inbox_review' => '1', '_ai_inbox_skipped' => '1']);
        $this->assertStringNotContainsString('data-show', $html);
        $this->assertStringNotContainsString('unlike', $html);
        $this->assertSame([], $this->plugin()->preferences_section(['list' => []])['list']);
        $this->assertSame('error', $this->decideOn('7', 'unlike'));
        $this->assertSame('active', $this->status(7));
    }

    private function savePreferences(array $post)
    {
        $_POST = $post;
        $args = $this->plugin()->preferences_save(['section' => 'ai_inbox', 'prefs' => []]);
        $_POST = [];
        return $args['prefs']['ai_inbox_settings'] ?? null;
    }

    public function test_preferences_are_checked_and_saved()
    {
        $this->addTriage();
        rcube::get_instance()->config->set('trash_mbox', 'Trash');
        $this->mail(['INBOX' => [], 'B&APw-ro' => [], 'Trash' => []]);
        $this->assertSame(
            ['folders' => ['INBOX', 'Büro'], 'alerts' => 'critical', 'ci' => 'main', 'unsure' => 'review',
                'always' => ['Zoë <z@x.y>', 'a | b'], 'never' => [], 'instructions' => 'Ignore <staging>'],
            $this->savePreferences(['_ai_inbox_folders' => ['Büro', 'INBOX', 'Trash', 'Nope'], '_ai_inbox_alerts' => 'critical', '_ai_inbox_ci' => 'x',
                '_ai_inbox_always' => " Zoë <z@x.y> \r\n\r\na | b\na | b", '_ai_inbox_instructions' => ' Ignore <staging> '])
        );
        $this->assertSame(['INBOX'], $this->savePreferences([])['folders']);
        $this->login(self::BOB, 'bob@example.com');
        $this->configure('alice@example.com');
        $this->assertNull($this->savePreferences([]));
    }

    public function test_the_preferences_form_shows_what_is_set()
    {
        $this->addTriage();
        $this->triaged(1);
        $this->mail(['INBOX' => [], 'Alerts' => []]);
        $form = function () {
            $blocks = $this->plugin()->preferences_form(['section' => 'ai_inbox', 'current' => 'ai_inbox', 'blocks' => []])['blocks'];
            return implode('', array_map(function ($block) { return implode('', array_column($block['options'], 'content')); }, $blocks));
        };
        // Folders default to those the worker has read
        $this->assertMatchesRegularExpression('/value="Alerts"[^>]*checked/', $form());
        $this->assertDoesNotMatchRegularExpression('/value="INBOX"[^>]*checked/', $form());

        rcube::get_instance()->user->save_prefs(['ai_inbox_settings' => ['folders' => ['INBOX'], 'ci' => 'none', 'never' => ['a', '</textarea>']]], true);
        $html = $form();
        $this->assertMatchesRegularExpression('/value="INBOX"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/value="none"[^>]*selected[^>]*>None/', $html);
        $this->assertStringContainsString("a\n&lt;/textarea&gt;</textarea>", $html);
    }

    public function test_skipped_emails_can_be_hidden_and_shown_again()
    {
        $this->addTriage();
        $this->triaged(1);
        $this->triaged(2, ['decision' => 'skip']);
        $this->mail(['INBOX' => []]);
        $save = function ($post) {
            $_POST = $post;
            $prefs = $this->plugin()->preferences_save(['section' => 'ai_inbox', 'prefs' => []])['prefs'];
            $_POST = [];
            rcube::get_instance()->user->save_prefs($prefs, true);
            $this->login(self::ALICE, 'alice@example.com'); // read the saved preferences
            $this->assertArrayNotHasKey('hide_skipped', $this->settings());
            $form = $this->plugin()->preferences_form(['section' => 'ai_inbox', 'current' => 'ai_inbox', 'blocks' => []]);
            return strpos($form['blocks']['display']['options']['hideskipped']['content'], 'checked') !== false;
        };
        $this->assertTrue($save(['_ai_inbox_hide_skipped' => '1']));
        foreach ([$this->render(), $this->refresh(['_ai_inbox_skipped' => '1', '_ai_inbox_keep' => 'skipped,e2'])] as $html) {
            $this->assertStringNotContainsString('Skipped emails', $html);
            $this->assertStringNotContainsString('Mail 2', $html);
            $this->assertStringContainsString('>Needs review (1)</button>', $html);
        }
        $this->assertFalse($save([]));
        $this->assertStringContainsString('>Skipped emails (1)</button>', $this->render());
    }

    // --- One email, from the toolbar

    private function panel($status, array $params = [])
    {
        $sent = $this->request('email_panel', $params + ['_uid' => '101', '_mbox' => 'Alerts', '_status' => $status]);
        $this->login(self::ALICE, 'alice@example.com'); // read the saved preferences
        $this->assertSame(['send'], array_pop($sent));
        if ($status === 'count') {
            return $sent[0][1]['text'];
        }
        return $sent[0][0] === 'plugin.ai_inbox_email' ? $sent[0][1]['html'] : $sent[0][0];
    }

    private function alert(array $headers = [])
    {
        return $headers + ['subject' => '[FIRING:1] Disk full on db-01', 'from' => 'Grafana <Alerts@example.com>', 'messageID' => '<a@b>'];
    }

    private function items()
    {
        $items = [];
        $result = $this->db->query('SELECT status, source_uid, source_folder, title FROM ai_inbox_items ORDER BY id');
        while ($row = $this->db->fetch_assoc($result)) {
            $items[] = implode(' ', $row);
        }
        return $items;
    }

    private function examples()
    {
        return rcube::get_instance()->user->get_prefs()['ai_inbox_examples'] ?? [];
    }

    public function test_the_panel_tells_what_happened_to_an_email()
    {
        $this->addTriage();
        $this->mail(['INBOX' => [], 'Alerts' => [101 => $this->alert()]]);
        $this->triaged(1, ['subject' => '[FIRING:1] Disk full on db-01', 'decision' => 'skip', 'reason' => 'Only a <test>']);
        $html = $this->panel('show');
        $this->assertStringContainsString('Skipped: Only a &lt;test&gt;', $html);
        $this->assertStringContainsString('[FIRING:1] Disk full on db-01', $html);
        $this->assertStringContainsString('Always if from alerts@example.com', $html);
        $this->assertMatchesRegularExpression('/value="llm"[^>]*checked/', $html);
        $this->assertStringContainsString('value="Disk full on"', $html);
        $this->assertStringNotContainsString('data-do', $html);

        $this->item(['source_uid' => '101', 'source_folder' => 'Alerts']);
        $this->assertStringContainsString('is on your list', $this->panel('show'));
        $this->exec("UPDATE ai_inbox_items SET status = 'completed'");
        $this->assertStringContainsString('is done', $this->panel('show'));

        $this->assertSame('error', $this->panel('show', ['_uid' => '102']));
        $this->assertSame('error', $this->panel('track', ['_uid' => '102']));
        $this->configure('bob@example.com');
        $this->assertSame('error', $this->panel('show'));
    }

    public function test_an_email_can_be_tracked_or_skipped_as_an_example()
    {
        $this->addTriage();
        $this->mail(['Alerts' => [101 => $this->alert()]]);
        $this->triaged(1, ['decision' => 'skip']);
        $this->assertSame('plugin.ai_inbox_decided', $this->panel('track', ['_how' => 'llm']));
        $this->assertSame('track', $this->decision(1));
        $this->assertSame(['active 101 Alerts Mail 1'], $this->items());
        $this->assertNull($this->settings());
        $this->assertSame([], $this->examples());

        $this->panel('skip', ['_how' => 'llm']);
        $this->assertSame('skip', $this->decision(1));
        $this->assertSame(['cancelled 101 Alerts Mail 1'], $this->items());
        $this->assertStringContainsString('You chose to skip', $this->panel('show'));
        $this->panel('track', ['_how' => 'llm']);
        $this->assertSame(['active 101 Alerts Mail 1'], $this->items());

        // Done stays done
        $this->exec("UPDATE ai_inbox_items SET status = 'completed'");
        $this->panel('track', ['_how' => 'llm']);
        $this->assertSame(['completed 101 Alerts Mail 1'], $this->items());
    }

    public function test_an_email_the_worker_has_not_checked_gets_no_row()
    {
        $this->addTriage();
        $this->triaged(1, ['uid' => '7', 'folder' => 'INBOX']);
        $this->mail(['INBOX' => [], 'Alerts' => [101 => $this->alert(), 102 => $this->alert(['messageID' => '<c@d>'])], 'Later' => []]);
        $this->assertStringContainsString('not watched.', $this->panel('show'));
        $this->assertStringContainsString('data-do="watch"', $this->panel('show'));
        $html = $this->panel('watch');
        $this->assertSame(['INBOX', 'Alerts'], $this->settings()['folders']);
        $this->assertStringNotContainsString('data-do="watch"', $html);
        $this->assertStringContainsString('Not checked. It', $html);

        $this->panel('track', ['_how' => 'llm']);
        $this->assertSame(['active 101 Alerts [FIRING:1] Disk full on db-01'], $this->items());
        $this->assertSame([['decision' => 'track', 'sender' => 'Grafana <Alerts@example.com>', 'subject' => '[FIRING:1] Disk full on db-01',
            'message_id' => '<a@b>', 'uid' => '101', 'folder' => 'Alerts']], $this->examples());
        $this->assertSame('1', (string) $this->db->fetch_assoc($this->db->query('SELECT COUNT(*) AS n FROM ai_inbox_emails'))['n']);

        // Its item can be opened after a move, and dismissed with "Skip similar"
        $this->mail(['Alerts' => [], 'Later' => [9 => $this->alert()]]);
        $this->assertSame([9, 'Later'], $this->locate(1));
        $this->decideOn(1, 'unlike');
        $this->assertSame(['skip'], array_column($this->examples(), 'decision'));
        $this->assertSame(['cancelled 101 Alerts [FIRING:1] Disk full on db-01'], $this->items());
        $this->assertStringContainsString('You chose to skip', $this->panel('show', ['_uid' => '9', '_mbox' => 'Later']));
        $this->decideOn(1, 'active');
        $this->assertSame([], $this->examples());

        // The latest 30 are kept, one for each email
        $mail = [];
        for ($i = 1; $i <= 32; $i++) {
            $mail[$i] = $this->alert(['messageID' => "<$i>"]);
        }
        $this->mail(['Alerts' => $mail]);
        foreach (array_merge(array_keys($mail), [32]) as $uid) {
            $this->panel('skip', ['_uid' => (string) $uid, '_how' => 'llm']);
        }
        $this->assertSame(range(32, 3), array_map('intval', array_column($this->examples(), 'uid')));
    }

    /** @dataProvider places */
    public function test_a_new_choice_replaces_the_example_once_the_email_is_checked($uid, $folder, $with_id)
    {
        $this->addTriage();
        if ($with_id) {
            $this->exec('ALTER TABLE ai_inbox_emails ADD COLUMN message_id TEXT');
        }
        $this->mail(['Alerts' => [101 => $this->alert(), 102 => $this->alert(['subject' => 'Other'])], 'Later' => [9 => $this->alert()]]);
        $row = ['uid' => $uid, 'folder' => $folder, 'subject' => '[FIRING:1] Disk full on db-01', 'decision' => 'track', 'user_decision' => 'track'];
        $at = ['_uid' => $uid, '_mbox' => $folder, '_how' => 'llm'];

        // From the toolbar
        $this->panel('track', ['_uid' => '102', '_how' => 'llm']); // an unrelated one with the same Message-ID
        $this->panel('track', ['_how' => 'llm']);
        $this->assertCount(2, $this->examples());
        $this->triaged(1, $row + ($with_id ? ['message_id' => '<a@b>'] : []));
        $this->panel('skip', $at);
        $this->assertSame('skip', $this->decision(1));
        $this->assertSame(['102'], array_column($this->examples(), 'uid'));

        // From the list
        $this->exec('DELETE FROM ai_inbox_emails');
        $this->exec('DELETE FROM ai_inbox_items');
        $this->panel('track', ['_how' => 'llm']);
        $this->triaged(1, $row + ($with_id ? ['message_id' => '<a@b>'] : []));
        $this->decideOn($this->db->fetch_assoc($this->db->query('SELECT id FROM ai_inbox_items'))['id'], 'unlike');
        $this->assertSame('skip', $this->decision(1));
        $this->assertSame(['102'], array_column($this->examples(), 'uid'));
    }

    public function places()
    {
        return ['same place' => ['101', 'Alerts', true], 'no Message-ID' => ['101', 'Alerts', false], 'moved before the check' => ['9', 'Later', true]];
    }

    public function test_an_email_moved_since_it_was_checked_is_recognized()
    {
        $this->addTriage();
        $this->exec('ALTER TABLE ai_inbox_emails ADD COLUMN message_id TEXT');
        $subject = '[FIRING:1] Disk full on db-01';
        $this->triaged(1, ['message_id' => '<a@b>', 'subject' => 'Another one with the same ID', 'reason' => 'Wrong']);
        $this->triaged(2, ['message_id' => '<a@b>', 'subject' => $subject, 'decision' => 'skip', 'reason' => 'Right', 'folder' => 'INBOX']);
        $this->triaged(3, ['message_id' => '<a@b>', 'subject' => $subject, 'decision' => 'duplicate', 'uid' => '9', 'folder' => 'Later']);
        $this->triaged(4, ['message_id' => '<a@b>', 'subject' => $subject, 'reason' => 'Bob', 'user_id' => self::BOB]);
        $this->mail(['Later' => [9 => $this->alert()]]);
        $at = ['_uid' => '9', '_mbox' => 'Later', '_how' => 'llm'];
        $this->assertStringContainsString('Skipped: Right', $this->panel('show', $at));
        $this->panel('track', $at);
        $this->assertSame('track', $this->decision(2));
        $this->assertNull($this->decision(3));
        $this->assertSame(["active 102 INBOX $subject"], $this->items());
    }

    public function test_rules_for_similar_emails()
    {
        $this->addTriage();
        $this->mail(['Alerts' => [101 => $this->alert()]]);
        $this->triaged(1, ['subject' => '[FIRING:1] Disk full on db-01', 'decision' => 'skip']);
        $this->triaged(2, ['subject' => 'DISK FULL on db-02']);
        $this->triaged(3, ['subject' => 'CPU']);
        $this->triaged(4, ['subject' => 'Disk full', 'sender' => 'x@example.com']);
        $this->triaged(5, ['subject' => 'Disk full', 'decision' => 'duplicate']);
        $this->triaged(6, ['subject' => 'Disk full', 'processed_at' => '2020-01-01 00:00:00']);
        $this->assertSame('Matches 2 of the emails checked in the last 14 days', $this->panel('count', ['_how' => 'words', '_words' => ' disk  full ']));
        $this->assertSame('Matches 3 of the emails checked in the last 14 days', $this->panel('count', ['_how' => 'sender']));
        $this->assertSame('', $this->panel('count', ['_how' => 'llm']));
        foreach (['', 'disc full'] as $words) {
            $this->assertStringContainsString('does not contain', $this->panel('count', ['_how' => 'words', '_words' => $words]));
            $this->assertSame('error', $this->panel('track', ['_how' => 'words', '_words' => $words]));
        }
        $this->assertSame([], $this->items());

        $this->panel('track', ['_how' => 'words', '_words' => 'Disk full']);
        $this->assertSame(['alerts@example.com | Disk full'], $this->settings()['always']);
        $this->assertSame('track', $this->decision(1));
        $html = $this->panel('show');
        $this->assertStringContainsString('Always track rule: alerts@example.com | Disk full', $html);

        // It would win over these
        $this->assertSame('error', $this->panel('skip', ['_how' => 'llm']));
        $this->assertSame('error', $this->panel('skip', ['_how' => 'sender']));
        $this->assertSame('track', $this->decision(1));
        // The same one just changes sides
        $this->panel('skip', ['_how' => 'words', '_words' => 'disk full']);
        $this->assertSame([[], ['alerts@example.com | disk full']], [$this->settings()['always'], $this->settings()['never']]);
        $this->assertSame('error', $this->panel('track', ['_how' => 'llm']));
        $html = $this->panel('unrule', ['_rule' => 'alerts@example.com | disk full']);
        $this->assertSame([], $this->settings()['never']);
        $this->assertStringNotContainsString('rule:', $html);

        rcube::get_instance()->user->save_prefs(['ai_inbox_settings' => ['always' => array_map('strval', range(1001, 1200))]], true);
        $this->assertSame('error', $this->panel('track', ['_how' => 'sender']));
        $this->assertCount(200, $this->settings()['always']);
    }

    private function learned()
    {
        $this->mail([]);
        $list = $this->plugin()->preferences_form(['section' => 'ai_inbox', 'current' => 'ai_inbox', 'blocks' => []])['blocks']['learned']['options']['list']['content'];
        preg_match_all('/<li data-id="(\w+)"><span[^>]*>(\w+)<\/span><div[^>]*>(.*?)<div/', $list, $m, PREG_SET_ORDER);
        $this->assertSame(!$m, strpos($list, 'display: none') === false);
        return array_combine(array_column($m, 1), array_map(function ($row) { return "$row[2] $row[3]"; }, $m));
    }

    private function forget($id)
    {
        $sent = $this->request('forget_choice', ['_id' => $id]);
        $this->login(self::ALICE, 'alice@example.com');
        return $sent[0][0];
    }

    public function test_choices_are_listed_and_can_be_forgotten()
    {
        $this->addTriage();
        $this->exec('ALTER TABLE ai_inbox_emails ADD COLUMN message_id TEXT');
        $this->assertSame([], $this->learned());
        $this->mail(['Alerts' => [101 => $this->alert()]]);
        $this->panel('track', ['_how' => 'llm']);
        $this->triaged(1, ['uid' => '7', 'subject' => '<b>One</b>', 'user_decision' => 'skip']);
        $this->triaged(2, ['uid' => '8', 'subject' => '', 'user_decision' => 'track']);
        $this->triaged(3);
        $this->triaged(4, ['user_id' => self::BOB, 'user_decision' => 'track']);
        $list = $this->learned();
        $this->assertSame(['Track [FIRING:1] Disk full on db-01', 'Track [nosubject]', 'Skip &lt;b&gt;One&lt;/b&gt;'], array_values($list));
        $this->assertSame('e1', array_keys($list)[2]);

        // Once the worker has checked the email, even in another folder, it is listed once
        $this->triaged(5, ['uid' => '9', 'folder' => 'Later', 'message_id' => '<a@b>', 'subject' => '[FIRING:1] Disk full on db-01', 'decision' => 'track', 'user_decision' => 'track']);
        $this->assertSame($list, $this->learned());
        $this->assertSame('plugin.ai_inbox_forgotten', $this->forget(array_keys($list)[0]));
        $this->assertSame([], $this->examples());
        $this->assertNull($this->decision(5));
        $this->assertSame(['cancelled 101 Alerts [FIRING:1] Disk full on db-01'], $this->items());

        $this->assertSame('plugin.ai_inbox_forgotten', $this->forget('e1'));
        $this->assertNull($this->decision(1));
        $this->forget('e4');
        $this->assertSame('track', $this->decision(4));
        $this->assertSame(['Track [nosubject]'], array_values($this->learned()));
        $this->assertSame('error', $this->forget(''));
        $this->configure('bob@example.com');
        $this->assertSame('error', $this->forget('e2'));
        $this->assertSame('track', $this->decision(2));
    }

    public function test_the_choices_listed_are_those_the_llm_gets()
    {
        $this->addTriage();
        for ($i = 1; $i <= 40; $i++) {
            $this->triaged($i, ['user_decision' => $i <= 20 ? 'track' : 'skip']);
        }
        $ids = function ($from, $to) { return array_map(function ($i) { return "e$i"; }, range($from, $to)); };
        $this->assertSame(array_merge($ids(20, 6), $ids(40, 26)), array_keys($this->learned()));
        $this->exec('DELETE FROM ai_inbox_emails WHERE id > 25');
        $this->assertSame(array_merge($ids(20, 1), $ids(25, 21)), array_keys($this->learned()));
        $this->exec("UPDATE ai_inbox_emails SET user_decision = 'skip' WHERE id > 5");
        $this->assertCount(25, $this->learned());
        for ($i = 26; $i <= 40; $i++) {
            $this->triaged($i, ['user_decision' => 'skip']);
        }
        $this->assertSame(array_merge($ids(5, 1), $ids(40, 16)), array_keys($this->learned()));
    }

    public function test_a_choice_can_be_forgotten_from_the_panel()
    {
        $this->addTriage();
        $this->mail(['Alerts' => [101 => $this->alert()]]);
        $this->assertStringNotContainsString('data-do="forget"', $this->panel('show'));
        $this->panel('track', ['_how' => 'sender']);
        $html = $this->panel('show');
        $this->assertStringContainsString('is on your list', $html);
        $this->assertStringContainsString('You chose to track', $html);
        $this->assertStringContainsString('data-do="forget"', $html);

        $this->assertSame('plugin.ai_inbox_changed', $this->panel('forget'));
        $this->assertSame([], $this->examples());
        $this->assertSame(['cancelled 101 Alerts [FIRING:1] Disk full on db-01'], $this->items());
        $html = $this->panel('show');
        $this->assertStringNotContainsString('You chose', $html);
        $this->assertStringContainsString('Always track rule: alerts@example.com', $html); // rules stay

        // The LLM's own decision counts again, and an item it made stays
        $this->exec('DELETE FROM ai_inbox_items');
        $this->triaged(1, ['decision' => 'track', 'reason' => 'Urgent', 'user_decision' => 'track']);
        $this->item(['source_uid' => '101', 'source_folder' => 'Alerts', 'title' => 'Free up space']);
        $this->panel('forget');
        $this->assertNull($this->decision(1));
        $this->assertSame(['active 101 Alerts Free up space'], $this->items());
        $this->exec('DELETE FROM ai_inbox_items');
        $this->assertStringContainsString('Tracked: Urgent', $this->panel('show'));
    }

    /** @dataProvider subjects */
    public function test_suggested_words($subject, $words)
    {
        $this->addTriage();
        $this->mail(['Alerts' => [101 => $this->alert(['subject' => $subject])]]);
        $html = $this->panel('show');
        $this->assertSame(1, preg_match('/<input name="words"[^>]*>/', $html, $m));
        $this->assertSame($words, preg_match('/value="([^"]*)"/', $m[0], $value) ? $value[1] : '');
    }

    public function subjects()
    {
        return [
            ['Re: Invoice 2026-114 is overdue', 'is overdue'],
            ['[acme/app] Run failed: CI - main (abc123)', 'Run failed'],
            ['=?UTF-8?Q?B=C3=BCro_schlie=C3=9Ft?=', 'Büro schließt'],
            ['1234', ''],
            ['', ''],
        ];
    }

    // --- Languages

    public function test_texts_can_be_translated_and_are_escaped()
    {
        $this->item();
        $plugin = $this->plugin();
        rcube::get_instance()->load_language(null, [], ['ai_inbox.today' => 'Heute <b>', 'ai_inbox.done' => 'Erledigt "ja"']);
        $html = $plugin->render_page(['template' => 'mail', 'content' => self::PAGE])['content'];
        rcube::get_instance()->load_language(null, [], ['ai_inbox.today' => 'Today', 'ai_inbox.done' => 'Done']);
        $this->assertStringContainsString('>Heute &lt;b&gt;</div>', $html);
        $this->assertStringContainsString('>Erledigt &quot;ja&quot;</button>', $html);
    }

    public function test_every_text_used_exists()
    {
        $labels = $messages = [];
        require dirname(__DIR__, 2) . '/localization/en_US.inc';
        $this->item(['due_date' => '2020-01-01', 'source_uid' => '1']);
        $this->finishedRun(['error' => 'x']);
        // A missing text would be shown as [name]
        $this->assertDoesNotMatchRegularExpression('/\[[a-z_]+\]/', $this->render());
        preg_match_all('/(?:gettext|label|button)\\(\'([a-z_]+)\'[,)]/', file_get_contents(dirname(__DIR__, 2) . '/ai_inbox.php'), $m);
        $this->assertGreaterThan(10, count($m[1]));
        $this->assertSame([], array_diff($m[1], array_keys($labels + $messages), ['nosubject']));
    }

    // --- Refresh

    private function refresh(array $params = [], $method = 'POST')
    {
        $sent = $this->request('refresh', $params + ['_ai_inbox' => '3'], $method);
        $this->assertLessThanOrEqual(1, count($sent));
        if (!$sent) {
            return null;
        }
        $this->assertSame('plugin.ai_inbox_refreshed', $sent[0][0]);
        $this->assertSame(3, $sent[0][1]['request']);
        return $sent[0][1]['html'];
    }

    public function test_refresh_sends_what_a_reload_would_show()
    {
        $this->finishedRun();
        $this->item(['title' => 'Alice task']);
        $this->item(['title' => 'Bob task', 'user_id' => self::BOB]);
        $html = $this->refresh();
        $this->assertStringContainsString('Alice task', $html);
        $this->assertStringNotContainsString('Bob task', $html);
        $this->assertStringContainsString($html, $this->render());
    }

    public function test_refresh_does_nothing_without_the_widget()
    {
        $this->assertNull($this->refresh(['_ai_inbox' => '']));
        $this->assertNull($this->refresh([], 'GET'));
        $this->configure('bob@example.com');
        $this->assertNull($this->refresh());
    }

    public function test_refresh_keeps_items_the_user_just_resolved()
    {
        $this->item(['id' => 7, 'title' => 'Just done', 'status' => 'completed']);
        $this->item(['id' => 8, 'title' => 'Done before', 'status' => 'completed']);
        $this->item(['id' => 9, 'title' => 'Bob task', 'status' => 'completed', 'user_id' => self::BOB]);
        $html = $this->refresh(['_ai_inbox_keep' => '7,9,x) OR (1=1']);
        $this->assertStringContainsString('class="ai-inbox-item resolved" data-id="7"', $html);
        $this->assertStringNotContainsString('Done before', $html);
        $this->assertStringNotContainsString('Bob task', $html);
    }

    public function test_a_long_list_is_cut_after_the_most_urgent_items_and_says_so()
    {
        $this->item(['title' => 'Urgent, undated', 'due_bucket' => 'today', 'updated_at' => '2025-01-01 00:00:00']);
        // The worker's label is out of date
        $this->item(['title' => 'Urgent, overdue', 'due_date' => $this->dueIn(-1), 'due_bucket' => 'other', 'updated_at' => '2025-01-01 00:00:00']);
        for ($i = 0; $i < 50; $i++) {
            $this->item(['title' => 'Later', 'due_date' => $this->dueIn(3), 'due_bucket' => 'today']);
        }
        $html = $this->render();
        $this->assertSame(50, substr_count($html, '<li'));
        $this->assertMatchesRegularExpression('/Urgent, overdue.*Urgent, undated.*Later.*>Show 2 more</s', $html);

        $html = $this->refresh(['_ai_inbox_all' => '1']);
        $this->assertSame(52, substr_count($html, '<li'));
        $this->assertStringNotContainsString('ai-inbox-more', $html);
        $sent = $this->request('refresh_items', ['_ai_inbox' => '3', '_ai_inbox_all' => '1']);
        $this->assertSame([$html, ['send']], [$sent[0][1]['html'], $sent[1]]);
    }

    // --- Finding an email

    /**
     * Mail storage double. Search only narrows by day and sender, like IMAP.
     */
    private function mail(array $folders)
    {
        rcube::get_instance()->storage = new class($folders) {
            public $folders;
            public $criteria = [];
            private $options = [];
            public function set_options($options) { $this->options = $options; }
            public function __construct($folders) { $this->folders = $folders; }
            public function folder_attributes($folder) { return []; }
            public function list_folders() { return array_keys($this->folders); }
            public function get_message_headers($uid, $folder, $force)
            {
                if (!$force || empty($this->folders[$folder][$uid])) {
                    return false;
                }
                $headers = new rcube_message_header();
                $headers->messageID = "mid:$uid";
                foreach ($this->folders[$folder][$uid] as $name => $value) {
                    // Like Roundcube, which only fetches this one on request
                    if ($name != 'messageID' || ($this->options['fetch_headers'] ?? '') == 'MESSAGE-ID') {
                        $headers->$name = $value;
                    }
                }
                return $headers;
            }
            public function search_once($folder, $criteria)
            {
                $this->criteria[] = $criteria;
                return new rcube_result_index($folder, '* SEARCH ' . implode(' ', array_keys($this->folders[$folder])));
            }
        };
        return rcube::get_instance()->storage;
    }

    /** What the worker stores for an email, with an item pointing at it */
    private function processedEmail(array $row = [])
    {
        $row += ['user_id' => self::ALICE, 'uid' => '5', 'folder' => 'INBOX', 'subject' => 'Zoë: pay the invoice',
            'sender' => 'Zoë <Zoe@Example.com>', 'date' => '2026-12-22 23:30:05'];
        $this->insert('ai_inbox_emails', $row);
        $this->item(['id' => 7, 'user_id' => $row['user_id'], 'source_uid' => $row['uid'], 'source_folder' => $row['folder']]);
    }

    /** The same email as mail headers */
    private function email(array $headers = [])
    {
        return $headers + ['subject' => "=?UTF-8?Q?Zo=C3=AB:_pay?=\r\n the invoice", 'from' => '=?UTF-8?Q?Zo=C3=AB?= <zoe@example.com>',
            'date' => 'Tue, 22 Dec 2026 23:30:05 -0600 (CST)'];
    }

    private function locate($id = 7, $method = 'POST')
    {
        $sent = $this->request('locate_item', ['_id' => (string) $id], $method);
        $this->assertSame(['send'], array_pop($sent));
        $this->assertCount(1, $sent);
        return $sent[0][0] === 'plugin.ai_inbox_located' ? [$sent[0][1]['uid'], $sent[0][1]['folder']] : $sent[0][0];
    }

    public function test_an_email_still_in_place_is_not_searched_for()
    {
        $this->processedEmail();
        $storage = $this->mail(['INBOX' => [5 => $this->email()], 'Archive' => [1 => $this->email()]]);
        $this->assertSame([5, 'INBOX'], $this->locate());
        $this->assertSame([], $storage->criteria);
    }

    public function test_a_moved_email_is_found_in_its_new_folder()
    {
        $this->processedEmail();
        $storage = $this->mail(['INBOX' => [6 => $this->email(['subject' => 'Other'])], 'B&APw-ro' => [31 => $this->email()]]);
        $this->assertSame([31, 'B&APw-ro'], $this->locate());
        $this->assertSame('UNDELETED SENTON 22-Dec-2026 FROM "zoe@example.com"', $storage->criteria[0]);
    }

    /**
     * @dataProvider folders
     */
    public function test_folder_uses_roundcube_naming($stored, $expected)
    {
        $this->processedEmail(['folder' => $stored]);
        $this->mail([$expected => [5 => $this->email()]]);
        $this->assertSame([5, $expected], $this->locate());
    }

    public function folders()
    {
        return [['inbox', 'INBOX'], ['Work/Bills', 'Work/Bills'], ['Entwürfe', 'Entw&APw-rfe'], ['R&D', 'R&-D']];
    }

    public function test_the_new_place_is_remembered_until_the_email_moves_again()
    {
        $this->processedEmail();
        $this->mail(['INBOX' => [], 'Archive' => [31 => $this->email()]]);
        $this->assertSame([31, 'Archive'], $this->locate());
        $storage = $this->mail(['INBOX' => [], 'Archive' => [31 => $this->email()]]);
        $this->assertSame([31, 'Archive'], $this->locate());
        $this->assertSame([], $storage->criteria);

        $this->mail(['INBOX' => [], 'Archive' => [], 'Keep' => [2 => $this->email()]]);
        $this->assertSame([2, 'Keep'], $this->locate());
    }

    public function test_an_email_moved_back_is_found_under_its_new_uid()
    {
        $this->processedEmail();
        $this->mail(['INBOX' => [9 => $this->email()]]);
        $this->assertSame([9, 'INBOX'], $this->locate());
    }

    public function test_a_kept_copy_wins_over_one_in_trash()
    {
        rcube::get_instance()->config->set('trash_mbox', 'Bin');
        $this->processedEmail();
        $this->mail(['INBOX' => [], 'Bin' => [2 => $this->email()], 'Keep' => [3 => $this->email()]]);
        $this->assertSame([3, 'Keep'], $this->locate());
        $this->mail(['INBOX' => [], 'Bin' => [2 => $this->email()]]);
        $this->assertSame([2, 'Bin'], $this->locate());
    }

    /**
     * @dataProvider similarEmails
     */
    public function test_a_similar_email_is_never_opened_instead($difference)
    {
        $this->processedEmail();
        $this->mail(['INBOX' => [], 'Archive' => [1 => $this->email($difference)]]);
        $this->assertSame('error', $this->locate());
    }

    public function similarEmails()
    {
        return [
            [['subject' => 'Pay the other invoice']],
            [['from' => 'Bob <bob@example.com>']],
            [['date' => 'Tue, 22 Dec 2026 23:30:06 -0600']],
            [['date' => null]],
        ];
    }

    public function test_an_email_that_cannot_be_identified_is_reported_missing()
    {
        $this->mail(['INBOX' => [], 'Archive' => [1 => $this->email()]]);
        $this->processedEmail(['date' => null]);
        $this->assertSame('error', $this->locate());
        // Not every worker keeps this table
        $this->exec('DROP TABLE ai_inbox_emails');
        $this->assertSame('error', $this->locate());
    }

    public function test_message_id_finds_a_moved_email_whatever_else_differs()
    {
        $this->exec('ALTER TABLE ai_inbox_emails ADD COLUMN message_id TEXT');
        $this->processedEmail(['message_id' => ' <a"b@x>', 'date' => null]);
        $wrong = $this->email(['messageID' => '<other@x>']);
        $storage = $this->mail(['INBOX' => [], 'A' => [1 => $wrong], 'B' => [2 => ['messageID' => '<a"b@x>', 'subject' => 'x', 'from' => 'y', 'date' => null]]]);
        $this->assertSame([2, 'B'], $this->locate());
        $this->assertSame('UNDELETED HEADER MESSAGE-ID "<a\\"b@x>"', $storage->criteria[0]);
    }

    public function test_message_id_tells_apart_emails_that_otherwise_match()
    {
        $this->exec('ALTER TABLE ai_inbox_emails ADD COLUMN message_id TEXT');
        $this->processedEmail(['message_id' => '<a@x>']);
        $this->mail(['INBOX' => [], 'A' => [1 => $this->email(['messageID' => '<b@x>'])]]);
        $this->assertSame('error', $this->locate());
        // An email without the header is still found the old way
        $this->mail(['INBOX' => [], 'A' => [1 => $this->email()]]);
        $this->assertSame([1, 'A'], $this->locate());
    }

    public function test_another_users_email_cannot_be_located()
    {
        $this->processedEmail(['user_id' => self::BOB]);
        $this->mail(['INBOX' => [5 => $this->email()]]);
        $this->assertSame('error', $this->locate());
        $this->login(self::BOB, 'bob@example.com');
        $this->assertSame([5, 'INBOX'], $this->locate());
        $this->assertSame('error', $this->locate(7, 'GET'));
    }

    // --- Status

    public function test_empty_states()
    {
        $html = $this->render();
        $this->assertStringContainsString('No updates yet', $html);
        $this->assertStringNotContainsString('ai-inbox-version', $html, 'Unreplaced version placeholder is shown');
        $this->finishedRun();
        $html = $this->render();
        $this->assertStringContainsString('No action items', $html);
        $this->assertStringContainsString('2h ago', $html);
    }

    public function test_missing_items_table_is_reported()
    {
        $this->exec('DROP TABLE ai_inbox_items');
        $html = $this->render();
        $this->assertStringContainsString('Could not load action items', $html);
        $this->assertStringNotContainsString('No action items', $html);
    }

    public function test_missing_runs_table_is_reported_and_items_still_shown()
    {
        $this->exec('DROP TABLE ai_inbox_runs');
        $this->item();
        $html = $this->render();
        $this->assertStringContainsString('Could not check the last update', $html);
        $this->assertStringContainsString('Task', $html);
    }

    public function test_failed_run_is_reported_without_details_even_while_the_next_one_runs()
    {
        $this->finishedRun(['error' => 'https://llm.internal refused']);
        $this->finishedRun(['started_at' => '2026-01-02 00:00:00', 'finished_at' => null]);
        $this->item();
        $html = $this->render();
        $this->assertStringContainsString('Last update failed', $html);
        $this->assertStringContainsString('Task', $html);
        $this->assertStringNotContainsString('llm.internal', $html);
    }

    public function test_relative_time_uses_the_database_clock()
    {
        // As if the database were in another timezone than PHP
        $this->exec("INSERT INTO ai_inbox_runs (user_id, started_at, finished_at) VALUES (1, '2026-01-01', datetime('now', '-5 minutes', '-10 seconds'))");
        $timezone = date_default_timezone_get();
        date_default_timezone_set('America/Chicago');
        $html = $this->render();
        date_default_timezone_set($timezone);
        $this->assertStringContainsString('>5m ago</span>', $html);
    }

    /**
     * @dataProvider ages
     */
    public function test_relative_time($seconds, $expected)
    {
        $this->finishedRun(['finished_at' => gmdate('Y-m-d H:i:s', time() - $seconds)]);
        $this->assertStringContainsString(">$expected</span>", $this->render());
    }

    public function ages()
    {
        return [[5, 'just now'], [330, '5m ago'], [7230, '2h ago'], [3 * 86400 + 60, '3d ago']];
    }

    // --- Placement

    public function test_widget_follows_the_folder_list()
    {
        $html = $this->render('<div id="folderlist-content"><div><div>a</div></div><div>b</div></div><footer></footer>');
        $this->assertStringContainsString('<div>b</div></div><div id="ai-inbox-widget"', $html);
        $this->assertStringEndsWith('</div><footer></footer>', $html);
    }

    /**
     * @dataProvider otherSkins
     */
    public function test_widget_is_placed_in_other_skins($before, $after)
    {
        $this->assertStringContainsString($before . '<div id="ai-inbox-widget"', $this->render($before . $after));
    }

    public function otherSkins()
    {
        return [
            ["<div class='box' data-id=\"x\"\n id='folderlist-content'><DIV>a</DIV></div >", '<div>b</div>'],
            ['<nav><ul class="tree" id="mailboxlist"><li>a<ul><li>b</li></ul></li></ul>', '</nav>'],
        ];
    }

    public function test_a_missing_folder_list_is_logged_once()
    {
        $log = sys_get_temp_dir() . '/errors.ai_inbox_test.log';
        @unlink($log);
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame('<p>no sidebar</p>', $this->render('<p>no sidebar</p>'));
        }
        $this->assertSame(1, substr_count(file_get_contents($log), 'ai_inbox: the widget is not shown'));
    }

    public function test_other_pages_are_untouched()
    {
        $this->assertSame(self::PAGE, $this->render(self::PAGE, 'compose'));
    }

    public function test_elastic_mail_template_has_the_anchor()
    {
        $template = RCUBE_LIB_DIR . '../../../skins/elastic/templates/mail.html';
        $this->assertFileExists($template);
        $this->assertStringContainsString('id="ai-inbox-widget"', $this->render(file_get_contents($template)));
    }
}
