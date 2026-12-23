<?php

/**
 * AI Inbox plugin for Roundcube
 *
 * Displays LLM-generated action items in the sidebar and lets the user
 * resolve them. Data is populated by an external Python worker.
 *
 * @author Aaron Johnson
 */

class ai_inbox extends rcube_plugin
{
    // Only load on the mail task (the mailbox view).
    public $task = 'mail';

    // Replaced with git short hash at Docker build time. Not shown otherwise.
    const VERSION = '__BUILD_HASH__';

    // Items shown until the user asks for the rest
    const LIMIT = 50;

    // In display order. The names are also label names.
    const GROUPS = ['overdue', 'today', 'tomorrow', 'this_week', 'other', 'snoozed'];

    public function init()
    {
        $this->load_config();
        $this->add_texts('localization/');
        $this->register_action('plugin.ai_inbox.update', [$this, 'update_item']);
        $this->register_action('plugin.ai_inbox.locate', [$this, 'locate_item']);
        $this->register_action('plugin.ai_inbox.refresh', [$this, 'refresh_items']);
        // Roundcube's regular check for new mail, and its Refresh button
        $this->add_hook('refresh', [$this, 'refresh']);
        $this->add_hook('render_page', [$this, 'render_page']);

        // Only the page with the message list has the widget
        if (in_array((string) rcube::get_instance()->action, ['', 'index'], true) && $this->widget_allowed()) {
            $this->include_stylesheet('styles/ai_inbox.css');
            $this->include_script('scripts/ai_inbox.js');
        }
    }

    /**
     * Inject the AI Inbox widget into the mail page sidebar.
     *
     * The render_page hook receives ['template', 'content', 'write'] and the
     * returned 'content' is what gets written to the page.
     */
    public function render_page($args)
    {
        if ($args['template'] !== 'mail') {
            return $args;
        }

        if (!$this->widget_allowed()) {
            return $args;
        }

        $this->share_timezone();
        $widget = html::div(['id' => 'ai-inbox-widget', 'class' => 'ai-inbox-widget'], $this->build_widget());
        // Below the folder list's container, or in it if a skin has no such container
        $content = $this->inject_after($args['content'], 'div', 'folderlist-content', $widget)
            ?? $this->inject_after($args['content'], 'ul', 'mailboxlist', $widget);

        if ($content !== null) {
            $args['content'] = $content;
        } elseif (empty($_SESSION['ai_inbox_not_shown'])) {
            $_SESSION['ai_inbox_not_shown'] = true; // log it once per session
            $skin = rcube::get_instance()->config->get('skin');
            rcube::write_log('errors', "ai_inbox: the widget is not shown, because the folder list was not found in the page (skin: $skin)");
        }

        return $args;
    }

    /**
     * Ajax action: send the current items, for "Show more".
     */
    public function refresh_items()
    {
        $this->refresh([]);
        rcube::get_instance()->output->send();
    }

    /**
     * Send the current items along with Roundcube's own refresh. The script
     * adds a number to requests from pages that have the widget, and uses it to
     * tell whether the answer is still wanted.
     */
    public function refresh($args)
    {
        $request = (int) rcube_utils::get_input_string('_ai_inbox', rcube_utils::INPUT_POST);
        if ($request && $this->widget_allowed()) {
            $keep = rcube_utils::get_input_string('_ai_inbox_keep', rcube_utils::INPUT_POST);
            $all = (bool) rcube_utils::get_input_string('_ai_inbox_all', rcube_utils::INPUT_POST);
            $snoozed = (bool) rcube_utils::get_input_string('_ai_inbox_snoozed', rcube_utils::INPUT_POST);
            rcube::get_instance()->output->command('plugin.ai_inbox_refreshed', [
                'request' => $request,
                'html' => $this->build_widget(array_filter(array_map('intval', explode(',', $keep))), $all, $snoozed),
            ]);
        }
        return $args;
    }

    /**
     * Ajax action: mark an item done, dismiss it, snooze it, or undo any of these.
     *
     * Reads POST data only, because Roundcube checks the CSRF token on POST.
     */
    public function update_item()
    {
        $id = (int) rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);
        $status = rcube_utils::get_input_string('_status', rcube_utils::INPUT_POST);
        $until = $status === 'snoozed' ? $this->future_date(rcube_utils::get_input_string('_until', rcube_utils::INPUT_POST)) : null;
        $output = rcube::get_instance()->output;

        // A snoozed item stays active: the worker still has to know about it
        $valid = $status !== 'snoozed' || $until;
        if ($valid && $this->set_status($id, $until ? 'active' : $status) && $this->set_snooze($id, $until)) {
            $output->command('plugin.ai_inbox_updated', [
                'id' => $id,
                'status' => $status,
                'note' => $until ? $this->snooze_note($until) : '',
            ]);
        } else {
            $output->show_message($this->gettext('updatefailed'), 'error');
        }
        $output->send();
    }

    /**
     * @return DateTime|null Null unless it is a valid date after today
     */
    private function future_date($text)
    {
        $date = $this->parse_date($text);
        return $date && $date->format('Y-m-d') > $this->today() ? $date : null;
    }

    /**
     * Snoozed items of the current user. Kept in the Roundcube preferences, so
     * that the worker's tables need no change.
     *
     * @return string[] Item ID => date (Y-m-d) on which it is shown again
     */
    private function snoozed()
    {
        $prefs = rcube::get_instance()->user->get_prefs();
        $today = $this->today();
        return array_filter((array) ($prefs['ai_inbox_snoozed'] ?? []), function ($until) use ($today) {
            return $until > $today;
        });
    }

    /**
     * @param DateTime|null $until Null to end the snooze
     */
    private function set_snooze($id, $until)
    {
        $snoozed = $this->snoozed();
        if (!$until && !isset($snoozed[$id])) {
            return true;
        }
        unset($snoozed[$id]);
        if ($until) {
            $snoozed[$id] = $until->format('Y-m-d');
        }
        return rcube::get_instance()->user->save_prefs(['ai_inbox_snoozed' => $snoozed ?: null], true);
    }

    private function snooze_note($until)
    {
        return $this->gettext(['name' => 'snoozeduntil', 'vars' => ['date' => $this->format_date($until)]]);
    }

    /**
     * @return bool False on failure, or if the item isn't this user's
     */
    private function set_status($id, $status)
    {
        // The same values the worker writes
        if (!in_array($status, ['active', 'completed', 'cancelled'], true) || !$this->widget_allowed()) {
            return false;
        }
        $db = rcube::get_instance()->get_dbh();
        $result = $db->query(
            'UPDATE ai_inbox_items SET status = ? WHERE id = ? AND ' . $this->owner_condition($db),
            $status,
            $id
        );
        return $result && $db->affected_rows($result) > 0;
    }

    /**
     * Ajax action: tell the script where an item's email is now.
     */
    public function locate_item()
    {
        $id = (int) rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);
        $output = rcube::get_instance()->output;

        if ($found = $this->locate($id)) {
            $output->command('plugin.ai_inbox_located', ['id' => $id, 'uid' => $found[0], 'folder' => $found[1]]);
        } else {
            $output->show_message($this->gettext('emailnotfound'), 'error');
        }
        $output->send();
    }

    /**
     * Moving an email gives it a new UID, so the stored one stops working.
     * Then look for the same email in every folder.
     *
     * @return array|null [UID, folder]
     */
    private function locate($id)
    {
        if (!$this->widget_allowed()) {
            return null;
        }
        $rcube = rcube::get_instance();
        $db = $rcube->get_dbh();
        $owner = $this->owner_condition($db);
        $item = $db->fetch_assoc($db->query(
            "SELECT source_uid, source_folder FROM ai_inbox_items WHERE id = ? AND $owner",
            $id
        ));
        if (!$item || !(int) $item['source_uid']) {
            return null;
        }

        $uid = (int) $item['source_uid'];
        $stored_folder = $item['source_folder'] ?: 'INBOX';
        $folder = $this->folder_id($stored_folder);
        $storage = $rcube->get_storage();
        // Where it was found last time, then where the worker saw it
        foreach ([$_SESSION['ai_inbox_moved'][$id] ?? null, [$uid, $folder]] as $place) {
            // Skip the cache: it may still hold a message that has been moved
            if ($place && $storage->get_message_headers($place[0], $place[1], true)) {
                return $place;
            }
        }

        $email = $db->fetch_assoc($db->query(
            // Not every worker version has message_id, so don't name the columns
            "SELECT * FROM ai_inbox_emails WHERE uid = ? AND folder = ? AND $owner",
            (string) $uid,
            $stored_folder
        ));
        if (!$email) {
            return null;
        }

        $folders = $this->search_folders($storage);
        // Not among the headers Roundcube fetches by default
        $storage->set_options(['fetch_headers' => 'MESSAGE-ID']);
        foreach ($this->search_criteria($email) as $criteria) {
            foreach ($folders as $folder) {
                foreach ($storage->search_once($folder, $criteria)->get() as $uid) {
                    $headers = $storage->get_message_headers($uid, $folder, true);
                    if ($headers && $this->is_email($headers, $email)) {
                        return $_SESSION['ai_inbox_moved'][$id] = [(int) $uid, $folder];
                    }
                }
            }
        }
        return null;
    }

    /**
     * IMAP searches that can find the email, best first.
     */
    private function search_criteria($email)
    {
        $criteria = [];
        $id = $this->squash($email['message_id'] ?? '');
        if ($id !== '' && !preg_match('/[^\x20-\x7E]/', $id)) {
            $criteria[] = 'UNDELETED HEADER MESSAGE-ID ' . rcube_imap_generic::escape($id, true);
        }
        if (!empty($email['date'])) {
            // Like the stored date, SENTON uses the date as written in the
            // email, whatever its timezone
            $sent = 'UNDELETED SENTON ' . date('j-M-Y', strtotime($email['date']));
            $sender = $this->address($email['sender']);
            if ($sender !== '' && !preg_match('/[^\x20-\x7E]/', $sender)) {
                $sent .= ' FROM ' . rcube_imap_generic::escape($sender, true);
            }
            $criteria[] = $sent;
        }
        return $criteria;
    }

    /**
     * Whether these headers belong to the email the worker stored. Without a
     * Message-ID on both sides, the sent time, sender and subject must match.
     */
    private function is_email($headers, $email)
    {
        $id = $this->squash($email['message_id'] ?? '');
        $found = $this->squash($headers->messageID);
        if (strpos($found, 'mid:') === 0) {
            $found = ''; // Roundcube's placeholder for an email without one
        }
        if ($id !== '' && $found !== '') {
            return $id === $found;
        }
        return !empty($email['date'])
            && $this->sent_time($headers->date) === substr($email['date'], 0, 19)
            && $this->address($headers->from) === $this->address($email['sender'])
            && $this->squash($headers->get('subject')) === $this->squash($email['subject']);
    }

    /**
     * All folders, with Junk and Trash last so that a kept copy wins.
     */
    private function search_folders($storage)
    {
        $config = rcube::get_instance()->config;
        $last = array_filter([$config->get('junk_mbox'), $config->get('trash_mbox')]);
        $folders = $storage->list_folders();
        return array_merge(array_diff($folders, $last), array_intersect($last, $folders));
    }

    /**
     * Time as written in a Date header, without converting its timezone. This
     * is how the worker stores it.
     */
    private function sent_time($header)
    {
        if (!preg_match('/(\d{1,2})\s+([a-z]{3})[a-z]*\s+(\d{4})\s+(\d{1,2}):(\d{2})(?::(\d{2}))?/i', (string) $header, $m)) {
            return null;
        }
        $month = date('m', strtotime("1 $m[2] 2000"));
        return sprintf('%04d-%s-%02d %02d:%02d:%02d', $m[3], $month, $m[1], $m[4], $m[5], $m[6] ?? 0);
    }

    private function address($from)
    {
        $list = rcube_mime::decode_address_list((string) $from, 1);
        return strtolower($list ? reset($list)['mailto'] : '');
    }

    /**
     * Header folding leaves different whitespace in the worker and Roundcube.
     */
    private function squash($text)
    {
        return preg_replace('/\s+/', '', (string) $text);
    }

    /**
     * @param int[] $keep         IDs of items to include even if resolved or snoozed
     * @param bool  $all          Whether to go past the limit
     * @param bool  $show_snoozed Whether to list the snoozed items too
     */
    private function build_widget($keep = [], $all = false, $show_snoozed = false)
    {
        $items = $this->get_items($keep);
        $snoozed = 0; // hidden ones
        if ($items && !$show_snoozed) {
            $shown = array_filter($items, function ($item) {
                return $item['group'] !== 'snoozed';
            });
            $snoozed = count($items) - count($shown);
            $items = array_values($shown);
        }
        $more = $all || !$items ? 0 : max(0, count($items) - self::LIMIT);
        if ($more) {
            $items = array_slice($items, 0, self::LIMIT);
        }
        return $this->render_items($items, $this->get_last_run(), $more, $snoozed);
    }

    /**
     * Username that owns every row in the tables, or null in per-user mode.
     */
    private function single_user()
    {
        $user = rcube::get_instance()->config->get('ai_inbox_single_user');
        return $user === null || $user === '' ? null : (string) $user;
    }

    /**
     * In single-user mode the rows carry no owner, so only the configured user
     * may see them. Everyone else gets no widget at all.
     */
    private function widget_allowed()
    {
        $rcube = rcube::get_instance();
        if (!$rcube->get_user_id()) {
            return false;
        }
        $owner = $this->single_user();
        return $owner === null || $owner === (string) $rcube->get_user_name();
    }

    /**
     * SQL condition limiting a query to the current user's rows.
     */
    private function owner_condition($db)
    {
        if ($this->single_user() !== null) {
            return '1 = 1';
        }
        return 'user_id = ' . $db->quote(rcube::get_instance()->get_user_id(), 'integer');
    }

    /**
     * @param int[] $keep IDs of items to include even if resolved, and to leave in place if snoozed
     *
     * @return array|null Items, most urgent first, or null if they could not be read
     */
    private function get_items($keep)
    {
        $db = rcube::get_instance()->get_dbh();
        $kept = $keep ? ' OR id IN (' . implode(', ', $keep) . ')' : '';
        $result = $db->query(
            // Not every worker version has due_date, so don't name the columns
            "SELECT * FROM ai_inbox_items
             WHERE (status = 'active'$kept) AND " . $this->owner_condition($db) . "
             ORDER BY updated_at DESC, id DESC"
        );
        if (!$result) {
            return null;
        }

        $items = [];
        $snoozed = $this->snoozed();
        while ($row = $db->fetch_assoc($result)) {
            $item = $this->with_due_date($row);
            $id = (int) $item['id'];
            $item['until'] = $item['status'] === 'active' && isset($snoozed[$id]) ? $this->parse_date($snoozed[$id]) : null;
            if ($item['until'] && !in_array($id, $keep, true)) {
                $item['group'] = 'snoozed';
            }
            $items[] = $item;
        }

        // In the order they are shown: by group, then soonest first and undated
        // last. Ties keep the order of the query.
        $groups = array_flip(self::GROUPS);
        $keys = [];
        foreach ($items as $i => $item) {
            $date = $item['group'] === 'snoozed' ? $item['until'] : $item['due'];
            $keys[] = [$groups[$item['group']], $date ? $date->format('Y-m-d') : '9999-99-99', $i];
        }
        array_multisort($keys, $items);
        return $items;
    }

    /**
     * Add 'due' (date or null) and 'group' to an item. The group follows from
     * the due date and the user's own "today", so it stays right between worker
     * runs. Items without a date keep the bucket the worker gave them.
     */
    private function with_due_date($item)
    {
        $due = $this->parse_date(substr((string) ($item['due_date'] ?? ''), 0, 10));

        if (!$due) {
            $item['due'] = null;
            // The value may come from an LLM: never drop an item over a bad label
            $bucket = $item['due_bucket'] ?? '';
            $item['group'] = in_array($bucket, ['today', 'tomorrow', 'this_week'], true) ? $bucket : 'other';
            return $item;
        }

        // Compare calendar dates, both as midnight UTC
        $days = (int) $this->parse_date($this->today())->diff($due)->format('%r%a');
        if ($days < 0) {
            $group = 'overdue';
        } elseif ($days === 0) {
            $group = 'today';
        } elseif ($days === 1) {
            $group = 'tomorrow';
        } else {
            $group = $days <= 7 ? 'this_week' : 'other';
        }
        $item['due'] = $due;
        $item['group'] = $group;
        return $item;
    }

    /**
     * @return DateTime|null Midnight UTC, or null if it isn't a valid Y-m-d date
     */
    private function parse_date($text)
    {
        $date = DateTime::createFromFormat('!Y-m-d', $text, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d') === $text ? $date : null;
    }

    /**
     * Today's date (Y-m-d) in the user's Roundcube timezone.
     */
    private function today()
    {
        return (new DateTime('now', $this->timezone()))->format('Y-m-d');
    }

    private function timezone()
    {
        try {
            return new DateTimeZone((string) rcube::get_instance()->config->get('timezone'));
        } catch (Exception $e) {
            return new DateTimeZone('UTC');
        }
    }

    /**
     * Save the user's timezone where the worker can read it. By default
     * Roundcube detects it from the browser and keeps it only in the session.
     */
    private function share_timezone()
    {
        $user = rcube::get_instance()->user;
        $timezone = $this->timezone()->getName();
        $prefs = $user->get_prefs();
        if (($prefs['ai_inbox_timezone'] ?? null) !== $timezone) {
            $user->save_prefs(['ai_inbox_timezone' => $timezone], true);
        }
    }

    /**
     * Latest finished run. A run still in progress is skipped so that it does
     * not hide the outcome of the one before it.
     *
     * @return array|null|false Run, null if none finished yet, false on failure
     */
    private function get_last_run()
    {
        $db = rcube::get_instance()->get_dbh();
        $result = $db->query(
            // The database's clock is in the same timezone as the worker's times, unlike PHP's clock
            "SELECT finished_at, error, " . $db->now() . " AS now FROM ai_inbox_runs
             WHERE finished_at IS NOT NULL AND " . $this->owner_condition($db) . "
             ORDER BY started_at DESC, id DESC LIMIT 1"
        );
        if (!$result) {
            return false;
        }
        return $db->fetch_assoc($result) ?: null;
    }

    /**
     * Folder name in the encoding Roundcube uses internally. The worker stores
     * plain UTF-8; Roundcube addresses folders in modified UTF-7.
     */
    private function folder_id($folder)
    {
        if (strcasecmp($folder, 'INBOX') === 0) {
            return 'INBOX';
        }
        return rcube_charset::convert($folder, RCUBE_CHARSET, 'UTF7-IMAP');
    }

    private function render_items($items, $last_run, $more, $snoozed)
    {
        // The script makes both of these work with the mouse, touch and keyboard
        $handle = html::div([
            'class' => 'ai-inbox-resize-handle',
            'role' => 'separator',
            'aria-orientation' => 'horizontal',
            'aria-label' => $this->gettext('resize'),
            'tabindex' => '0',
        ]);
        $header = html::div(
            ['class' => 'ai-inbox-header', 'role' => 'button', 'tabindex' => '0', 'aria-expanded' => 'true'],
            html::span(['class' => 'ai-inbox-title'], $this->label('title'))
            . html::span(
                ['class' => 'ai-inbox-header-right'],
                (self::VERSION !== '' && strpos(self::VERSION, '__') !== 0 ? html::span(['class' => 'ai-inbox-version', 'title' => $this->gettext('version')], self::VERSION) : '')
                . ($last_run && $last_run['finished_at']
                    ? html::span(['class' => 'ai-inbox-updated'], $this->esc($this->relative_time($last_run['finished_at'], $last_run['now'])))
                    : '')
                . html::span(['class' => 'ai-inbox-toggle', 'aria-hidden' => 'true'], '▾')
            )
        );

        $notice = null;
        if ($items === null) {
            // Details are in Roundcube's error log
            $notice = 'itemsfailed';
        } elseif ($last_run === false) {
            $notice = 'runsfailed';
        } elseif (!empty($last_run['error'])) {
            // The raw error can contain hostnames and URLs, so don't show it
            $notice = 'lastrunfailed';
        }
        $body = $notice ? html::div(['class' => 'ai-inbox-error', 'role' => 'alert'], $this->label($notice)) : '';
        if ($items === []) {
            $body .= html::div(['class' => 'ai-inbox-empty'], $this->label($last_run === null ? 'noupdates' : 'noitems'));
        }

        $grouped = [];
        foreach ((array) $items as $item) {
            $grouped[$item['group']][] = $item;
        }
        foreach (self::GROUPS as $group) {
            if (!empty($grouped[$group])) {
                $body .= html::div(
                    ['class' => 'ai-inbox-section ai-inbox-' . $group],
                    html::div(['class' => 'ai-inbox-section-title'], $this->label($group))
                    . html::tag('ul', ['class' => 'ai-inbox-list'], implode('', array_map([$this, 'render_item'], $grouped[$group])))
                );
            }
        }

        foreach (['more' => $more, 'snoozed' => $snoozed] as $what => $count) {
            if ($count) {
                $body .= html::tag(
                    'button',
                    ['type' => 'button', 'class' => 'ai-inbox-more', 'data-show' => $what],
                    $this->label('show' . $what, ['n' => $count])
                );
            }
        }

        return $handle . $header . html::div(['class' => 'ai-inbox-body'], $body);
    }

    private function render_item($item)
    {
        $attrs = ['class' => 'ai-inbox-item', 'data-id' => (int) $item['id']];
        if ($item['status'] !== 'active' || $item['until']) {
            $attrs['class'] .= ' resolved';
        }
        $title = ['class' => 'ai-inbox-item-title'];
        if (!empty($item['source_uid'])) {
            $attrs['data-uid'] = $item['source_uid'];
            $title['type'] = 'button';
        }

        $html = html::tag(isset($title['type']) ? 'button' : 'span', $title, $this->esc($item['title']));
        if (!empty($item['description'])) {
            $html .= html::span(['class' => 'ai-inbox-item-desc'], $this->esc($item['description']));
        }
        // Today and Tomorrow already say when
        if ($item['due'] && !in_array($item['group'], ['today', 'tomorrow'], true)) {
            $html .= html::span(['class' => 'ai-inbox-item-due'], $this->label('due', ['date' => $this->format_date($item['due'])]));
        }
        if (!empty($item['source_subject'])) {
            $html .= html::span(['class' => 'ai-inbox-item-source'], $this->esc($item['source_subject']));
        }
        $html .= html::span(['class' => 'ai-inbox-item-note'], $item['until'] ? $this->esc($this->snooze_note($item['until'])) : '');

        return html::tag('li', $attrs, $html . $this->item_buttons($item['title']));
    }

    /**
     * The script shows Undo in place of the others once an item is resolved or
     * snoozed, and the snooze choices once Snooze is clicked.
     */
    private function item_buttons($title)
    {
        $button = function ($label, $attrs) use ($title) {
            $attrs += ['type' => 'button', 'class' => 'ai-inbox-action', 'aria-label' => $this->gettext($label) . ': ' . $title];
            return html::tag('button', $attrs, $this->label($label));
        };
        $day = function ($days) {
            return $this->parse_date($this->today())->modify("+$days days")->format('Y-m-d');
        };

        return html::div(
            ['class' => 'ai-inbox-item-actions'],
            $button('done', ['data-status' => 'completed'])
            . $button('dismiss', ['data-status' => 'cancelled'])
            . $button('snooze', ['data-snooze' => 'toggle', 'aria-expanded' => 'false'])
            . $button('undo', ['data-status' => 'active'])
        ) . html::tag(
            // Not html::div(), which drops the hidden attribute
            'div',
            ['class' => 'ai-inbox-item-snooze', 'hidden' => 'hidden'],
            $button('tomorrow', ['data-status' => 'snoozed', 'data-until' => $day(1)])
            . $button('inaweek', ['data-status' => 'snoozed', 'data-until' => $day(7)])
            . html::tag('input', ['type' => 'date', 'min' => $day(1), 'aria-label' => $this->gettext('snoozedate')])
            . $button('setdate', ['data-status' => 'snoozed'])
        );
    }

    /**
     * Text in the user's language, as HTML.
     */
    private function label($name, $vars = [])
    {
        return $this->esc($this->gettext(['name' => $name, 'vars' => $vars]));
    }

    private function format_date($date)
    {
        return $date->format(rcube::get_instance()->config->get('date_format') ?: 'Y-m-d');
    }

    /**
     * Both times come from the database, so they are in the same timezone.
     */
    private function relative_time($datetime, $now)
    {
        $seconds = strtotime(substr($now, 0, 19) . ' UTC') - strtotime(substr($datetime, 0, 19) . ' UTC');
        foreach (['daysago' => 86400, 'hoursago' => 3600, 'minutesago' => 60] as $label => $unit) {
            if ($seconds >= $unit) {
                return $this->gettext(['name' => $label, 'vars' => ['n' => floor($seconds / $unit)]]);
            }
        }
        return $this->gettext('justnow');
    }

    private function esc($str)
    {
        return htmlspecialchars((string) $str, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Insert $widget right after the element with this tag and id.
     *
     * @return string|null Null if there is no such element
     */
    private function inject_after($content, $tag, $id, $widget)
    {
        if (!preg_match("~<$tag\\s(?:[^>]*\\s)?id=([\"'])$id\\1[^>]*>~i", $content, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        // Find its end, counting nested elements of the same kind
        $end = $m[0][1] + strlen($m[0][0]);
        $depth = 1;
        while ($depth > 0) {
            if (!preg_match("~<(/?)$tag(?=[\\s>])[^>]*>~i", $content, $m, PREG_OFFSET_CAPTURE, $end)) {
                return null;
            }
            $depth += $m[1][0] === '/' ? -1 : 1;
            $end = $m[0][1] + strlen($m[0][0]);
        }

        return substr($content, 0, $end) . $widget . substr($content, $end);
    }
}
