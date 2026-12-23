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

    public function init()
    {
        $this->load_config();
        $this->register_action('plugin.ai_inbox.update', [$this, 'update_item']);
        $this->register_action('plugin.ai_inbox.locate', [$this, 'locate_item']);
        $this->add_hook('render_page', [$this, 'render_page']);
        $this->include_stylesheet('styles/ai_inbox.css');
        $this->include_script('scripts/ai_inbox.js');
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
        $widget = $this->build_widget();
        $args['content'] = $this->inject_after_div($args['content'], 'folderlist-content', $widget);

        return $args;
    }

    /**
     * Ajax action: mark an item done, dismiss it, or undo either.
     *
     * Reads POST data only, because Roundcube checks the CSRF token on POST.
     */
    public function update_item()
    {
        $id = (int) rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);
        $status = rcube_utils::get_input_string('_status', rcube_utils::INPUT_POST);
        $output = rcube::get_instance()->output;

        if ($this->set_status($id, $status)) {
            $output->command('plugin.ai_inbox_updated', ['id' => $id, 'status' => $status]);
        } else {
            $output->show_message('Could not update the action item', 'error');
        }
        $output->send();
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
            $output->show_message('Could not find this email. It may have been deleted.', 'error');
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
            "SELECT subject, sender, date FROM ai_inbox_emails WHERE uid = ? AND folder = ? AND $owner",
            (string) $uid,
            $stored_folder
        ));
        if (!$email || empty($email['date'])) {
            return null;
        }

        $sender = $this->address($email['sender']);
        // Like the stored date, SENTON uses the date as written in the email,
        // whatever its timezone
        $criteria = 'UNDELETED SENTON ' . date('j-M-Y', strtotime($email['date']));
        if ($sender !== '' && !preg_match('/[^\x20-\x7E]/', $sender)) {
            $criteria .= ' FROM ' . rcube_imap_generic::escape($sender, true);
        }

        foreach ($this->search_folders($storage) as $folder) {
            foreach ($storage->search_once($folder, $criteria)->get() as $uid) {
                $headers = $storage->get_message_headers($uid, $folder, true);
                if ($headers
                    && $this->sent_time($headers->date) === substr($email['date'], 0, 19)
                    && $this->address($headers->from) === $sender
                    && $this->squash($headers->get('subject')) === $this->squash($email['subject'])
                ) {
                    return $_SESSION['ai_inbox_moved'][$id] = [(int) $uid, $folder];
                }
            }
        }
        return null;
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

    private function build_widget()
    {
        $items = $this->get_items();
        $last_run = $this->get_last_run();

        return html::div(
            ['id' => 'ai-inbox-widget', 'class' => 'ai-inbox-widget'],
            $this->render_items($items, $last_run)
        );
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
     * @return array|null Active items, or null if they could not be read
     */
    private function get_items()
    {
        $db = rcube::get_instance()->get_dbh();
        $result = $db->query(
            // Not every worker version has due_date, so don't name the columns
            "SELECT * FROM ai_inbox_items
             WHERE status = 'active' AND " . $this->owner_condition($db) . "
             ORDER BY
               CASE due_bucket
                 WHEN 'today' THEN 1
                 WHEN 'tomorrow' THEN 2
                 WHEN 'this_week' THEN 3
                 ELSE 4
               END,
               updated_at DESC
             LIMIT 50"
        );
        if (!$result) {
            return null;
        }

        $items = [];
        while ($row = $db->fetch_assoc($result)) {
            $items[] = $this->with_due_date($row);
        }

        // Soonest first, undated last. Ties keep the order of the query.
        $order = array_flip(array_keys($items));
        uksort($items, function ($a, $b) use ($items, $order) {
            $due_a = $items[$a]['due'] ? $items[$a]['due']->format('Y-m-d') : '9999-99-99';
            $due_b = $items[$b]['due'] ? $items[$b]['due']->format('Y-m-d') : '9999-99-99';
            return strcmp($due_a, $due_b) ?: $order[$a] - $order[$b];
        });
        return array_values($items);
    }

    /**
     * Add 'due' (date or null) and 'group' to an item. The group follows from
     * the due date and the user's own "today", so it stays right between worker
     * runs. Items without a date keep the bucket the worker gave them.
     */
    private function with_due_date($item)
    {
        $utc = new DateTimeZone('UTC');
        $text = substr((string) ($item['due_date'] ?? ''), 0, 10);
        $due = DateTime::createFromFormat('!Y-m-d', $text, $utc);

        if (!$due || $due->format('Y-m-d') !== $text) {
            $item['due'] = null;
            // The value may come from an LLM: never drop an item over a bad label
            $bucket = $item['due_bucket'] ?? '';
            $item['group'] = in_array($bucket, ['today', 'tomorrow', 'this_week'], true) ? $bucket : 'other';
            return $item;
        }

        // Compare calendar dates, both as midnight UTC
        $days = (int) (new DateTime($this->today(), $utc))->diff($due)->format('%r%a');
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
            "SELECT finished_at, error FROM ai_inbox_runs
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

    private function render_items($items, $last_run)
    {
        $resizeHandle = html::div(['class' => 'ai-inbox-resize-handle']);

        $header = html::div(
            ['class' => 'ai-inbox-header'],
            html::span(['class' => 'ai-inbox-title'], 'AI Inbox')
            . html::span(
                ['class' => 'ai-inbox-header-right'],
                (self::VERSION !== '' && strpos(self::VERSION, '__') !== 0 ? html::span(['class' => 'ai-inbox-version', 'title' => 'Plugin version'], self::VERSION) : '')
                . ($last_run && $last_run['finished_at']
                    ? html::span(['class' => 'ai-inbox-updated'], $this->relative_time($last_run['finished_at']))
                    : '')
                . html::span(['class' => 'ai-inbox-toggle', 'title' => 'Collapse/Expand'], '▾')
            )
        );

        $notice = '';
        if ($items === null) {
            // Details are in Roundcube's error log
            $notice = 'Could not load action items';
        } elseif ($last_run === false) {
            $notice = 'Could not check the last update';
        } elseif (!empty($last_run['error'])) {
            // The raw error can contain hostnames and URLs, so don't show it
            $notice = 'Last update failed. Items may be out of date.';
        }
        if ($notice !== '') {
            $notice = html::div(['class' => 'ai-inbox-error', 'role' => 'alert'], $notice);
        }

        if (empty($items)) {
            $empty = '';
            if ($items !== null) {
                $empty = html::div(['class' => 'ai-inbox-empty'], $last_run === null ? 'No updates yet' : 'No action items');
            }
            return $resizeHandle . $header . html::div(['class' => 'ai-inbox-body'], $notice . $empty);
        }

        $groups = ['overdue' => 'Overdue', 'today' => 'Today', 'tomorrow' => 'Tomorrow', 'this_week' => 'This Week', 'other' => 'Other'];
        $grouped = [];
        foreach ($items as $item) {
            $grouped[$item['group']][] = $item;
        }

        $body = '';
        foreach ($groups as $key => $label) {
            if (empty($grouped[$key])) {
                continue;
            }

            $list = '';
            foreach ($grouped[$key] as $item) {
                $attrs = ['class' => 'ai-inbox-item', 'data-id' => (int) $item['id']];
                if (!empty($item['source_uid'])) {
                    $attrs['data-uid'] = $item['source_uid'];
                }

                $list .= html::tag(
                    'li',
                    $attrs,
                    html::span(['class' => 'ai-inbox-item-title'], $this->esc($item['title']))
                    . (!empty($item['description'])
                        ? html::span(['class' => 'ai-inbox-item-desc'], $this->esc($item['description']))
                        : '')
                    // Today and Tomorrow already say when
                    . ($item['due'] && !in_array($key, ['today', 'tomorrow'])
                        ? html::span(['class' => 'ai-inbox-item-due'], 'Due ' . $this->esc($this->format_date($item['due'])))
                        : '')
                    . (!empty($item['source_subject'])
                        ? html::span(['class' => 'ai-inbox-item-source'], $this->esc($item['source_subject']))
                        : '')
                    . $this->item_buttons($item['title'])
                );
            }

            $body .= html::div(
                ['class' => 'ai-inbox-section ai-inbox-' . $key],
                html::div(['class' => 'ai-inbox-section-title'], $this->esc($label))
                . html::tag('ul', ['class' => 'ai-inbox-list'], $list)
            );
        }

        return $resizeHandle . $header . html::div(['class' => 'ai-inbox-body'], $notice . $body);
    }

    /**
     * The script shows Undo in place of the others once an item is resolved.
     */
    private function item_buttons($title)
    {
        $html = '';
        foreach (['completed' => 'Done', 'cancelled' => 'Dismiss', 'active' => 'Undo'] as $status => $label) {
            $html .= html::tag('button', [
                'type' => 'button',
                'class' => 'ai-inbox-action',
                'data-status' => $status,
                'aria-label' => $label . ': ' . $title,
            ], $label);
        }
        return html::span(['class' => 'ai-inbox-item-actions'], $html);
    }

    private function format_date($date)
    {
        return $date->format(rcube::get_instance()->config->get('date_format') ?: 'Y-m-d');
    }

    private function relative_time($datetime)
    {
        $ts = strtotime($datetime);
        if (!$ts) {
            return '';
        }
        $diff = time() - $ts;
        if ($diff < 60) {
            return 'just now';
        }
        if ($diff < 3600) {
            return floor($diff / 60) . 'm ago';
        }
        if ($diff < 86400) {
            return floor($diff / 3600) . 'h ago';
        }
        return floor($diff / 86400) . 'd ago';
    }

    private function esc($str)
    {
        return htmlspecialchars((string) $str, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Insert $widget immediately after the closing tag of the <div> whose
     * opening tag contains id="$id". Handles nested divs by depth counting.
     */
    private function inject_after_div($content, $id, $widget)
    {
        $openTag = '<div id="' . $id . '"';
        $pos = strpos($content, $openTag);
        if ($pos === false) {
            return $content;
        }

        $tagEnd = strpos($content, '>', $pos);
        if ($tagEnd === false) {
            return $content;
        }

        $depth = 1;
        $i = $tagEnd + 1;
        $len = strlen($content);

        while ($i < $len && $depth > 0) {
            $nextOpen = $this->next_div_open($content, $i);
            $nextClose = strpos($content, '</div>', $i);

            if ($nextClose === false) {
                break;
            }
            if ($nextOpen !== false && $nextOpen < $nextClose) {
                $depth++;
                $i = $nextOpen + 4;
            } else {
                $depth--;
                $i = $nextClose + 6;
            }
        }

        return substr($content, 0, $i) . $widget . substr($content, $i);
    }

    private function next_div_open($content, $from)
    {
        $i = $from;
        $len = strlen($content);
        while (($pos = strpos($content, '<div', $i)) !== false) {
            $next = $content[$pos + 4] ?? '';
            if ($next === ' ' || $next === '>') {
                return $pos;
            }
            $i = $pos + 4;
        }
        return false;
    }
}
