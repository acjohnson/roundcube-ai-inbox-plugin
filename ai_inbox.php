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
    // The widget is in the mail task, its preferences in the settings task.
    public $task = 'mail|settings';

    // Replaced with git short hash at Docker build time. Not shown otherwise.
    const VERSION = '__BUILD_HASH__';

    // Items or emails shown until the user asks for the rest
    const LIMIT = 50;

    // Days for which skipped emails are listed
    const SKIPPED_DAYS = 14;

    // Decisions about emails that have no row yet, kept in the preferences.
    // Also how many of all decisions the worker gives to the LLM.
    const EXAMPLES = 30;

    // Always track and Never track rules of each kind
    const RULES = 200;

    // Choices in the preferences, default first. The worker reads the same names.
    const CHOICES = [
        'alerts' => ['all', 'warning', 'critical', 'none'],
        'ci' => ['main', 'all', 'none'],
        'unsure' => ['review', 'track', 'skip'],
    ];

    // In display order. The names are also label names.
    const GROUPS = ['overdue', 'today', 'tomorrow', 'this_week', 'other', 'snoozed'];

    private $has_triage;

    public function init()
    {
        $this->load_config();
        $this->add_texts('localization/');

        if (rcube::get_instance()->task === 'settings') {
            $this->add_hook('preferences_sections_list', [$this, 'preferences_section']);
            $this->add_hook('preferences_list', [$this, 'preferences_form']);
            $this->add_hook('preferences_save', [$this, 'preferences_save']);
            $this->register_action('plugin.ai_inbox.forget', [$this, 'forget_choice']);
            // Saving shows the form again
            if (in_array((string) rcube::get_instance()->action, ['edit-prefs', 'save-prefs'], true)) {
                $this->include_stylesheet('styles/ai_inbox.css');
                $this->include_script('scripts/ai_inbox.js');
            }
            return;
        }

        $this->register_action('plugin.ai_inbox.update', [$this, 'update_item']);
        $this->register_action('plugin.ai_inbox.locate', [$this, 'locate_item']);
        $this->register_action('plugin.ai_inbox.email', [$this, 'email_panel']);
        $this->register_action('plugin.ai_inbox.refresh', [$this, 'refresh_items']);
        // Roundcube's regular check for new mail, and its Refresh button
        $this->add_hook('refresh', [$this, 'refresh']);
        $this->add_hook('render_page', [$this, 'render_page']);

        // Only the page with the message list has the widget. An email's own page
        // has just the toolbar button.
        $action = (string) rcube::get_instance()->action;
        $has_list = in_array($action, ['', 'index'], true);
        if (($has_list || $action === 'show') && $this->widget_allowed()) {
            $has_button = $this->has_triage();
            if ($has_list || $has_button) {
                $this->include_stylesheet('styles/ai_inbox.css');
                $this->include_script('scripts/ai_inbox.js');
            }
            if ($has_button) {
                // The contextmenu plugin copies its entries from the toolbar
                $this->add_button([
                    'type' => 'link',
                    'command' => 'plugin.ai_inbox.email',
                    'class' => 'button ai-inbox-email disabled',
                    'classact' => 'button ai-inbox-email',
                    'innerclass' => 'inner',
                    'label' => 'title',
                    'title' => 'emailbutton',
                    'domain' => $this->ID,
                ], 'toolbar');
            }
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
            $keep = ['item' => [], 'email' => [], 'cleared' => false];
            foreach (explode(',', rcube_utils::get_input_string('_ai_inbox_keep', rcube_utils::INPUT_POST)) as $id) {
                if ($id === 'skipped') {
                    $keep['cleared'] = true;
                    continue;
                }
                list($type, $id) = $this->parse_id($id);
                if ($id) {
                    $keep[$type][] = $id;
                }
            }
            $show = [];
            foreach (['all', 'snoozed', 'review', 'reviewall', 'skipped', 'skippedall'] as $what) {
                $show[$what] = (bool) rcube_utils::get_input_string("_ai_inbox_$what", rcube_utils::INPUT_POST);
            }
            rcube::get_instance()->output->command('plugin.ai_inbox_refreshed', [
                'request' => $request,
                'html' => $this->build_widget($keep, $show),
            ]);
        }
        return $args;
    }

    /**
     * Emails in the widget have IDs like "e12", items just "12".
     *
     * @return array ['item' or 'email', numeric ID]
     */
    private function parse_id($id)
    {
        return strpos($id, 'e') === 0 ? ['email', (int) substr($id, 1)] : ['item', (int) $id];
    }

    /**
     * Ajax action: mark an item done, dismiss it, snooze it, or undo any of
     * these. For an email: track or skip it, and also its sender, or undo that.
     * For "skipped": clear the list of skipped emails, or undo that.
     *
     * Reads POST data only, because Roundcube checks the CSRF token on POST.
     */
    public function update_item()
    {
        $id = rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);
        $status = rcube_utils::get_input_string('_status', rcube_utils::INPUT_POST);
        if ($id === 'skipped') {
            $this->clear_skipped($status);
            return;
        }
        list($type, $id) = $this->parse_id($id);
        if ($type === 'email' || $status === 'unlike') {
            $this->update_email($type, $id, $status);
            return;
        }
        $until = $status === 'snoozed' ? $this->future_date(rcube_utils::get_input_string('_until', rcube_utils::INPUT_POST)) : null;
        $output = rcube::get_instance()->output;

        // A snoozed item stays active: the worker still has to know about it
        $valid = $status !== 'snoozed' || $until;
        if ($valid && $this->set_status($id, $until ? 'active' : $status) && $this->set_snooze($id, $until)) {
            if ($status === 'active' && ($email = $this->source_email($id)) && $email['user_decision'] === 'skip') {
                $this->set_decision($email, null); // undo "Skip similar" too
            }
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
     * Hide the skipped emails there are so far, or undo that. Only the list
     * changes: the worker needs the rows to know what it has checked.
     */
    private function clear_skipped($status)
    {
        $rcube = rcube::get_instance();
        $previous = $_SESSION['ai_inbox_cleared'] ?? null; // for Undo
        $saved = false;
        if ($this->widget_allowed()) {
            if ($status === 'cleared') {
                // Up to the last one the user could know of, not what came in since
                $last = (int) rcube_utils::get_input_string('_until', rcube_utils::INPUT_POST);
                $cleared = $this->cleared();
                $saved = $last > $cleared && $rcube->user->save_prefs(['ai_inbox_cleared' => $last], true);
                if ($saved) {
                    $_SESSION['ai_inbox_cleared'] = $cleared;
                }
            } elseif ($status === 'active' && $previous !== null) {
                $saved = $rcube->user->save_prefs(['ai_inbox_cleared' => $previous ?: null], true);
                if ($saved) {
                    unset($_SESSION['ai_inbox_cleared']);
                }
            }
        }
        if ($saved) {
            $rcube->output->command('plugin.ai_inbox_updated', [
                'id' => 'skipped',
                'status' => $status,
                'note' => $status === 'cleared' ? $this->gettext('notecleared') : '',
            ]);
        } else {
            $rcube->output->show_message($this->gettext('clearfailed'), 'error');
        }
        $rcube->output->send();
    }

    private function skipped_hidden()
    {
        return !empty(rcube::get_instance()->user->get_prefs()['ai_inbox_hide_skipped']);
    }

    /** @return int ID of the last skipped email that the user has cleared from the list */
    private function cleared()
    {
        return (int) (rcube::get_instance()->user->get_prefs()['ai_inbox_cleared'] ?? 0);
    }

    /**
     * Save what the user decided about an email. The worker shows the LLM these
     * decisions as examples, so similar emails are handled alike.
     */
    private function update_email($type, $id, $status)
    {
        $output = rcube::get_instance()->output;
        $email = $this->widget_allowed() ? ($type === 'email' ? $this->get_email($id) : $this->source_email($id)) : null;
        if ($email && $this->decide($email, $status, $type === 'item' ? $id : null)) {
            $output->command('plugin.ai_inbox_updated', [
                'id' => $type === 'email' ? "e$id" : $id,
                'status' => $status,
                'note' => $status === 'active' ? '' : $this->email_note($status, $email),
            ]);
        } else {
            $output->show_message($this->gettext('updatefailed'), 'error');
        }
        $output->send();
    }

    private function decide($email, $status, $item_id)
    {
        $sender = $this->address($email['sender']);
        $id = (int) $email['id'];

        switch ($status) {
            case 'track':
                return $this->track_email($email) && $this->set_decision($email, 'track');
            case 'skip':
                return $this->set_decision($email, 'skip');
            case 'dismiss':
                // Only takes it off the list. The worker doesn't read this value.
                return $email['decision'] === 'review' && $this->set_decision($email, 'dismiss');
            case 'unlike':
                return $item_id && $this->set_status($item_id, 'cancelled') && $this->set_decision($email, 'skip');
            case 'always':
            case 'never':
                // Only offered once the email itself has been decided on
                if ($sender === '' || $email['user_decision'] !== ($status === 'always' ? 'track' : 'skip')) {
                    return false;
                }
                $_SESSION['ai_inbox_rules'][$id] = $this->sender_rule($sender); // for Undo
                return $this->set_rule($sender, $status);
            case 'active':
                if (isset($_SESSION['ai_inbox_rules'][$id])) {
                    if (!$this->set_rule($sender, $_SESSION['ai_inbox_rules'][$id])) {
                        return false;
                    }
                    unset($_SESSION['ai_inbox_rules'][$id]);
                }
                $item = $email['user_decision'] === 'track' ? $this->email_item($email) : null;
                return (!$item || $this->set_status($item['id'], 'cancelled')) && $this->set_decision($email, null);
        }
        return false;
    }

    private function set_decision($email, $decision)
    {
        if (!$email['id']) {
            return $this->set_example($email, $decision);
        }
        // The row counts from now on, so an example from before must not contradict it
        if (!$this->set_example($email, null)) {
            return false;
        }
        $db = rcube::get_instance()->get_dbh();
        return (bool) $db->query(
            'UPDATE ai_inbox_emails SET user_decision = ? WHERE id = ? AND ' . $this->owner_condition($db),
            $decision,
            $email['id']
        );
    }

    /**
     * Make an email an item right away, instead of waiting for the worker.
     */
    private function track_email($email)
    {
        if ($item = $this->email_item($email)) {
            return $this->set_status($item['id'], 'active');
        }
        $rcube = rcube::get_instance();
        $db = $rcube->get_dbh();
        $row = [
            'title' => $this->subject($email),
            'due_bucket' => 'other',
            'status' => 'active',
            'source_uid' => $email['uid'],
            'source_folder' => $email['folder'],
            'source_subject' => $email['subject'],
            'user_id' => $rcube->get_user_id(),
            'priority' => $email['priority'] ?: 'normal',
        ];
        $row = array_intersect_key($row, array_flip($db->list_cols('ai_inbox_items')));
        return (bool) $db->query(
            'INSERT INTO ai_inbox_items (' . implode(', ', array_keys($row)) . ')'
            . ' VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
            array_values($row)
        );
    }

    /** The latest item made from an email */
    private function email_item($email)
    {
        $db = rcube::get_instance()->get_dbh();
        return $db->fetch_assoc($db->limitquery(
            'SELECT id, status, title FROM ai_inbox_items WHERE source_uid = ? AND source_folder = ? AND '
            . $this->owner_condition($db) . ' ORDER BY id DESC',
            0,
            1,
            $email['uid'],
            $email['folder']
        ));
    }

    private function get_email($id)
    {
        if (!$this->has_triage()) {
            return null;
        }
        $db = rcube::get_instance()->get_dbh();
        return $db->fetch_assoc($db->query(
            'SELECT * FROM ai_inbox_emails WHERE id = ? AND ' . $this->owner_condition($db),
            $id
        )) ?: null;
    }

    /** The email an item was made from */
    private function source_email($item_id)
    {
        if (!$this->has_triage()) {
            return null;
        }
        $db = rcube::get_instance()->get_dbh();
        $owner = $this->owner_condition($db);
        $item = $db->fetch_assoc($db->query("SELECT source_uid, source_folder FROM ai_inbox_items WHERE id = ? AND $owner", $item_id));
        if (!$item) {
            return null;
        }
        $email = $db->fetch_assoc($db->query(
            "SELECT * FROM ai_inbox_emails WHERE uid = ? AND folder = ? AND $owner",
            (string) $item['source_uid'],
            $item['source_folder'] ?: 'INBOX'
        ));
        if ($email) {
            return $email;
        }
        // Tracked before the worker checked it, which it may have done since
        $example = $this->example_at((string) $item['source_uid'], $item['source_folder'] ?: 'INBOX');
        return $example ? $this->checked_email($example) ?: $example : null;
    }

    /**
     * Whether the worker saves its decisions. Older versions don't, and then
     * neither the emails nor the preferences are shown.
     */
    private function has_triage()
    {
        if ($this->has_triage === null) {
            $columns = rcube::get_instance()->get_dbh()->list_cols('ai_inbox_emails');
            $this->has_triage = !array_diff(['decision', 'reason', 'priority', 'user_decision', 'processed_at'], $columns);
        }
        return $this->has_triage;
    }

    /**
     * Emails that need the user's decision, or that were skipped lately.
     *
     * @param string $group 'review' or 'skipped'
     * @param int[]  $keep  IDs of emails to include even if decided on since
     * @param bool   $show  Whether to get the emails, not just their number
     * @param bool   $all   Whether to get all of them
     *
     * @return array ['count' => undecided ones, 'last' => highest ID, 'more' => how many
     *               are left out, 'emails' => high priority first, then newest first]
     */
    private function get_emails($group, $keep, $show, $all)
    {
        if (!$this->has_triage()) {
            return ['count' => 0, 'last' => 0, 'more' => 0, 'emails' => []];
        }
        $db = rcube::get_instance()->get_dbh();
        $where = $group === 'review'
            ? "decision = 'review' AND user_decision IS NULL"
            : "COALESCE(user_decision, decision) = 'skip' AND processed_at > " . $db->now(-86400 * self::SKIPPED_DAYS)
                . ' AND id > ' . $this->cleared();
        $owner = $this->owner_condition($db);
        $kept = $keep ? implode(', ', $keep) : '0';
        $count = $db->fetch_assoc($db->query("SELECT COUNT(*) AS n, MAX(id) AS last FROM ai_inbox_emails WHERE $where AND id NOT IN ($kept) AND $owner"));
        $emails = [];
        $more = (int) ($count['n'] ?? 0);
        if ($show) {
            // An email decided on stays in the group it was in
            $was = $group === 'review' ? "decision = 'review'" : "decision = 'skip'";
            $result = $db->limitquery(
                "SELECT * FROM ai_inbox_emails WHERE (($where AND id NOT IN ($kept)) OR ($was AND id IN ($kept))) AND $owner
                 ORDER BY CASE WHEN priority = 'high' THEN 0 ELSE 1 END, id DESC",
                0,
                $all ? 0 : self::LIMIT
            );
            while ($result && ($email = $db->fetch_assoc($result))) {
                $kept = in_array((int) $email['id'], $keep, true);
                $more -= $kept ? 0 : 1;
                $email['state'] = $kept ? $this->email_state($email) : null;
                $emails[] = $email;
            }
        }
        return ['count' => (int) ($count['n'] ?? 0), 'last' => (int) ($count['last'] ?? 0), 'more' => $more, 'emails' => $emails];
    }

    /** What the user last chose for an email, or null */
    private function email_state($email)
    {
        $rule = $this->sender_rule($this->address($email['sender']));
        if (($email['user_decision'] === 'track' && $rule === 'always') || ($email['user_decision'] === 'skip' && $rule === 'never')) {
            return $rule;
        }
        return $email['user_decision'] ?: null;
    }

    private function email_note($state, $email)
    {
        return $this->gettext(['name' => 'note' . $state, 'vars' => ['sender' => $this->address($email['sender'])]]);
    }

    // --- One email, from the toolbar or context menu

    /**
     * Ajax action: say what happened to the email that is open or selected,
     * and let the user decide on it and on similar ones.
     */
    public function email_panel()
    {
        $output = rcube::get_instance()->output;
        $status = rcube_utils::get_input_string('_status', rcube_utils::INPUT_POST);
        $how = rcube_utils::get_input_string('_how', rcube_utils::INPUT_POST);
        $words = trim(preg_replace('/\s+/u', ' ', rcube_utils::get_input_string('_words', rcube_utils::INPUT_POST, true)));
        $email = $this->shown_email();
        $error = $email ? null : $this->gettext('emailnotfound');

        if ($email && $status === 'count') {
            $rule = $this->similar_rule($email, $how, $words);
            $output->command('plugin.ai_inbox_counted', ['how' => $how, 'words' => $words, 'text' => $this->count_text($email, $rule)]);
            $output->send();
            return;
        }
        if ($email && in_array($status, ['track', 'skip'], true)) {
            $error = $this->decide_similar($email, $status, $how, $words);
            if ($error === null) {
                $output->command('plugin.ai_inbox_decided', []);
                $names = ['track' => 'savedtrack', 'skip' => 'savedskip'];
                $output->show_message($this->gettext($names[$status]) . ' '
                    . $this->gettext($this->similar_rule($email, $how, $words) === '' ? 'savedexample' : 'savedrule'), 'confirmation');
                $output->send();
                return;
            }
        } elseif ($email && $status === 'watch' && $this->can_watch($email['folder'])) {
            $settings = $this->settings();
            $settings['folders'] = array_values(array_unique(array_merge($this->watched_folders(), [$email['folder']])));
            $error = $this->save_settings($settings) ? null : $this->gettext('updatefailed');
        } elseif ($email && $status === 'forget') {
            $error = $this->forget($email) ? null : $this->gettext('updatefailed');
            if ($error === null) {
                $output->command('plugin.ai_inbox_changed', []); // its item may be gone
                $output->show_message($this->gettext('forgotten'), 'confirmation');
                $email = $this->shown_email();
            }
        } elseif ($email && $status === 'unrule') {
            $error = $this->set_rule(rcube_utils::get_input_string('_rule', rcube_utils::INPUT_POST, true), '') ? null : $this->gettext('updatefailed');
        }

        if ($error !== null) {
            $output->show_message($error, 'error');
        } else {
            $output->command('plugin.ai_inbox_email', ['title' => $this->gettext('title'), 'html' => $this->render_panel($email)]);
        }
        $output->send();
    }

    /**
     * The email the request is about, with what the worker stored about it.
     *
     * @return array|null Like a row of ai_inbox_emails, but 'id' is null if there is none.
     *                    Also 'here' => [UID, folder] of where the email is now.
     */
    private function shown_email()
    {
        $uid = (int) rcube_utils::get_input_string('_uid', rcube_utils::INPUT_POST);
        $mailbox = rcube_utils::get_input_string('_mbox', rcube_utils::INPUT_POST, true);
        if (!$uid || $mailbox === '' || !$this->widget_allowed() || !$this->has_triage()) {
            return null;
        }
        $rcube = rcube::get_instance();
        $storage = $rcube->get_storage();
        $storage->set_options(['fetch_headers' => 'MESSAGE-ID']);
        $headers = $storage->get_message_headers($uid, $mailbox, true);
        if (!$headers) {
            return null;
        }

        $folder = rcube_charset::convert($mailbox, 'UTF7-IMAP', RCUBE_CHARSET);
        $message_id = trim((string) $headers->messageID);
        if (strpos($message_id, 'mid:') === 0) {
            $message_id = ''; // Roundcube's placeholder for an email without one
        }
        $email = [
            'id' => null,
            'uid' => (string) $uid,
            'folder' => $folder,
            'subject' => trim(preg_replace('/\s+/u', ' ', (string) $headers->get('subject'))),
            'sender' => trim(preg_replace('/\s+/u', ' ', (string) $headers->get('from'))),
            'message_id' => $message_id,
            'decision' => null,
            'reason' => null,
            'priority' => null,
            'user_decision' => null,
        ];

        $email = ($this->checked_email($email) ?: []) + $email;
        $email['here'] = [(string) $uid, $folder];
        return $email;
    }

    /**
     * The row of an email known by its UID, folder, Message-ID, sender and
     * subject, even if the worker checked it in another folder.
     */
    private function checked_email($email)
    {
        $db = rcube::get_instance()->get_dbh();
        $where = 'uid = ? AND folder = ?';
        $values = [$email['uid'], $email['folder']];
        if ($email['message_id'] !== '' && in_array('message_id', $db->list_cols('ai_inbox_emails'), true)) {
            $where = "($where) OR message_id = ?"; // it may have been moved since
            $values[] = $email['message_id'];
        }
        $result = $db->query("SELECT * FROM ai_inbox_emails WHERE ($where) AND " . $this->owner_condition($db) . ' ORDER BY id', $values);
        $found = null;
        while ($result && ($row = $db->fetch_assoc($result))) {
            $here = (string) $row['uid'] === $email['uid'] && $row['folder'] === $email['folder'];
            // Different emails can have the same Message-ID
            if (!$here && ($this->address($row['sender']) !== $this->address($email['sender'])
                || $this->squash($row['subject']) !== $this->squash($email['subject']))) {
                continue;
            }
            // Copies have no decision of their own
            if (!$found || $found['decision'] === 'duplicate') {
                $found = $row;
            }
        }
        return $found;
    }

    /** The latest item made from this email, wherever it was at the time */
    private function shown_item($email)
    {
        $here = $email['here'] ?? [$email['uid'], $email['folder']];
        return $this->email_item($email) ?: $this->email_item(['uid' => $here[0], 'folder' => $here[1]]);
    }

    /**
     * Track or skip an email, and say what else that is for.
     *
     * @param string $how 'llm' to let the LLM judge what is similar, or a kind of rule: 'words' or 'sender'
     *
     * @return string|null Error message
     */
    private function decide_similar($email, $choice, $how, $words)
    {
        $rule = $this->similar_rule($email, $how, $words);
        if ($rule === null) {
            return $this->gettext('wordsmissing');
        }
        $list = $choice === 'track' ? 'always' : 'never';
        $other = $choice === 'track' ? 'never' : 'always';
        // "Always" wins over "never", and both win over the LLM
        if ($choice === 'skip' || $rule === '') {
            foreach ($this->matching_rules($email, $other) as $text) {
                if (mb_strtolower($text) !== mb_strtolower($rule)) {
                    return $this->gettext(['name' => 'rulefirst', 'vars' => ['rule' => $text]]);
                }
            }
        }
        $rules = array_map('mb_strtolower', $this->settings()[$list] ?? []);
        if ($rule !== '' && count($rules) >= self::RULES && !in_array(mb_strtolower($rule), $rules, true)) {
            return $this->gettext('rulesfull');
        }

        $item = $this->shown_item($email);
        if ($choice === 'skip') {
            $done = !$item || $item['status'] !== 'active' || $this->set_status($item['id'], 'cancelled');
        } elseif ($item) {
            // Done stays done: only what comes next is to be tracked
            $done = $item['status'] !== 'cancelled' || $this->set_status($item['id'], 'active');
        } else {
            $done = $this->track_email($email);
        }
        $done = $done && ($rule === '' || $this->set_rule($rule, $list));
        return $done && $this->set_decision($email, $choice) ? null : $this->gettext('updatefailed');
    }

    /**
     * @return string|null The rule, '' to let the LLM judge, or null if the subject doesn't have the words
     */
    private function similar_rule($email, $how, $words)
    {
        $sender = $this->address($email['sender']);
        if ($sender === '' || strpos($sender, '|') !== false) {
            $how = 'llm'; // the only one offered
        }
        if ($how === 'sender') {
            return $sender;
        }
        if ($how === 'words') {
            return $words !== '' && $this->rule_matches("$sender | $words", $email) ? "$sender | $words" : null;
        }
        return '';
    }

    /** As the worker does it */
    private function rule_matches($rule, $email)
    {
        $sender = mb_strtolower((string) $email['sender']);
        $subject = mb_strtolower((string) $email['subject']);
        $parts = array_map('trim', explode('|', mb_strtolower($rule), 2));
        if (count($parts) === 1) {
            return $parts[0] !== '' && (strpos($sender, $parts[0]) !== false || strpos($subject, $parts[0]) !== false);
        }
        return $parts[0] !== '' && $parts[1] !== '' && strpos($sender, $parts[0]) !== false && strpos($subject, $parts[1]) !== false;
    }

    /** @param string $list 'always' or 'never' */
    private function matching_rules($email, $list)
    {
        return array_values(array_filter($this->settings()[$list] ?? [], function ($rule) use ($email) {
            return $this->rule_matches($rule, $email);
        }));
    }

    /** How many of the latest emails a rule would have been for */
    private function count_text($email, $rule)
    {
        if ($rule === null) {
            return $this->gettext('wordsmissing');
        }
        if ($rule === '') {
            return '';
        }
        $db = rcube::get_instance()->get_dbh();
        $result = $db->query("SELECT sender, subject FROM ai_inbox_emails WHERE (decision IS NULL OR decision <> 'duplicate')
            AND processed_at > " . $db->now(-86400 * self::SKIPPED_DAYS) . ' AND ' . $this->owner_condition($db));
        $count = 0;
        while ($result && ($row = $db->fetch_assoc($result))) {
            $count += $this->rule_matches($rule, $row) ? 1 : 0;
        }
        return $this->gettext(['name' => 'rulecount', 'vars' => ['n' => $count, 'days' => self::SKIPPED_DAYS]]);
    }

    /** Decisions the worker can't find in its table, newest first */
    private function examples()
    {
        return (array) (rcube::get_instance()->user->get_prefs()['ai_inbox_examples'] ?? []);
    }

    private function is_example($example, $email)
    {
        $same_id = null; // unknown
        if ($example['message_id'] !== '' && trim($email['message_id'] ?? '') !== '') {
            $same_id = $example['message_id'] === trim($email['message_id']);
        }
        $place = [$example['uid'], $example['folder']];
        if ($same_id !== false && ($place === [(string) $email['uid'], $email['folder']] || $place === ($email['here'] ?? null))) {
            return true;
        }
        // Different emails can have the same Message-ID
        return $same_id && $this->address($example['sender']) === $this->address($email['sender'])
            && $this->squash($example['subject']) === $this->squash($email['subject']);
    }

    /** @return array|null Like a row of ai_inbox_emails, without 'id' */
    private function example_at($uid, $folder)
    {
        foreach ($this->examples() as $example) {
            if ($example['uid'] === $uid && $example['folder'] === $folder) {
                return $example + ['id' => null, 'user_decision' => $example['decision'], 'here' => [$uid, $folder]];
            }
        }
        return null;
    }

    /**
     * Save a decision about an email without a row, or null to forget it. The
     * email can't be given a row: the worker continues after the latest one in
     * a folder, and would miss any emails before it.
     */
    private function set_example($email, $decision)
    {
        $saved = $this->examples();
        $examples = array_filter($saved, function ($example) use ($email) {
            return !$this->is_example($example, $email);
        });
        if (!$decision && count($examples) === count($saved)) {
            return true; // nothing to change
        }
        if ($decision) {
            array_unshift($examples, [
                'decision' => $decision,
                'sender' => $email['sender'],
                'subject' => $email['subject'],
                'message_id' => $email['message_id'],
                'uid' => $email['here'][0],
                'folder' => $email['here'][1],
            ]);
        }
        return rcube::get_instance()->user->save_prefs(['ai_inbox_examples' => array_slice($examples, 0, self::EXAMPLES)], true);
    }

    /** @return string|null 'track', 'skip', or null if the user hasn't decided on this email */
    private function user_choice($email)
    {
        if ($email['user_decision'] || $email['id']) {
            return in_array($email['user_decision'], ['track', 'skip'], true) ? $email['user_decision'] : null;
        }
        foreach ($this->examples() as $example) {
            if ($this->is_example($example, $email)) {
                return $example['decision'];
            }
        }
        return null;
    }

    /**
     * Take back what the user decided about an email, so that the LLM no longer
     * gets it as an example. Rules stay as they are.
     */
    private function forget($email)
    {
        $item = $this->user_choice($email) === 'track' ? $this->shown_item($email) : null;
        // Keep what the worker has put on the list, or worked on since. An item
        // from track_email() has the subject as its title.
        if ($item && $item['status'] === 'active' && $item['title'] === $this->subject($email) && !$this->set_status($item['id'], 'cancelled')) {
            return false;
        }
        return $this->set_decision($email, null);
    }

    /**
     * The decisions the worker gives to the LLM as examples: the latest ones,
     * half of them "track" and half "skip" if there are enough of both.
     *
     * @return array[] Emails by the ID to forget them with
     */
    private function learned()
    {
        $db = rcube::get_instance()->get_dbh();
        $examples = $this->examples();
        $found = ['track' => [], 'skip' => []];
        foreach ($examples as $example) {
            $found[$example['decision']][$this->example_id($example)] = $example;
        }
        foreach (array_keys($found) as $decision) {
            $result = $db->limitquery(
                'SELECT * FROM ai_inbox_emails WHERE user_decision = ? AND ' . $this->owner_condition($db) . ' ORDER BY processed_at DESC, id DESC',
                0,
                self::EXAMPLES,
                $decision
            );
            while ($result && ($row = $db->fetch_assoc($result))) {
                $known = array_filter($examples, function ($example) use ($row) {
                    return $this->is_example($example, $row);
                });
                if (!$known) {
                    $found[$decision]['e' . $row['id']] = ['decision' => $decision] + $row;
                }
            }
        }
        $half = (int) (self::EXAMPLES / 2);
        $tracks = array_slice($found['track'], 0, max($half, self::EXAMPLES - count($found['skip'])), true);
        return $tracks + array_slice($found['skip'], 0, self::EXAMPLES - count($tracks), true);
    }

    private function example_id($example)
    {
        return 'x' . md5($example['uid'] . '/' . $example['folder']);
    }

    /**
     * Ajax action: forget a decision listed in the preferences.
     */
    public function forget_choice()
    {
        $output = rcube::get_instance()->output;
        $id = rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);
        $email = null;
        if ($this->widget_allowed() && $this->has_triage()) {
            if (strpos($id, 'e') === 0) {
                $email = $this->get_email($this->parse_id($id)[1]);
            }
            foreach ($this->examples() as $example) {
                if ($this->example_id($example) === $id) {
                    $example = $this->example_at($example['uid'], $example['folder']);
                    // The worker may have checked the email since
                    $email = ($this->checked_email($example) ?: []) + $example;
                }
            }
        }
        // Already gone is fine too, such as from another window
        if ($this->widget_allowed() && $id !== '' && (!$email || $this->forget($email))) {
            $output->command('plugin.ai_inbox_forgotten', ['id' => $id]);
            $output->show_message($this->gettext('forgotten'), 'confirmation');
        } else {
            $output->show_message($this->gettext('updatefailed'), 'error');
        }
        $output->send();
    }

    /** What happened to the email so far, and why. '' if only the user's own choice counts. */
    private function email_history($email)
    {
        $item = $this->shown_item($email);
        if ($item && $item['status'] !== 'cancelled') {
            return $this->gettext($item['status'] === 'active' ? 'historylisted' : 'historydone');
        }
        if ($this->user_choice($email)) {
            return '';
        }
        if ($email['user_decision'] === 'dismiss') {
            return $this->gettext('historydismissed');
        }
        if (!$email['id']) {
            return $this->gettext(in_array($email['folder'], $this->watched_folders(), true) ? 'historynone' : 'historyunwatched');
        }
        $names = ['track' => 'historytrack', 'skip' => 'historyskip', 'review' => 'historyreview'];
        $text = $this->gettext($names[$email['decision']] ?? 'historychecked');
        return trim((string) $email['reason']) !== '' ? $text . ': ' . $email['reason'] : $text;
    }

    /**
     * Part of the subject that similar emails may share: the longest one
     * without numbers and tags, which tend to differ.
     */
    private function suggest_words($subject)
    {
        $best = '';
        foreach (preg_split('/\[[^\]]*\]|[|:()]|\S*\d\S*/u', $subject) ?: [] as $part) {
            $part = trim($part, " \t-#,.");
            if (mb_strlen($part) > max(3, mb_strlen($best))) {
                $best = $part;
            }
        }
        return $best;
    }

    private function render_panel($email)
    {
        $subject = $this->subject($email);
        $html = html::div(['class' => 'ai-inbox-panel-subject'], $this->esc($subject));

        $history = $this->esc($this->email_history($email));
        if (!$email['id'] && !in_array($email['folder'], $this->watched_folders(), true) && $this->can_watch($email['folder'])) {
            $history .= ' ' . $this->panel_button('watchfolder', ['data-do' => 'watch'], $email['folder']);
        }
        if ($history !== '') {
            $html .= html::p('ai-inbox-panel-history', $history);
        }
        if ($choice = $this->user_choice($email)) {
            $html .= html::p('ai-inbox-panel-choice', $this->label('historyyou' . $choice) . ' '
                . $this->panel_button('forgetchoice', ['data-do' => 'forget'], $subject));
        }
        foreach (['always', 'never'] as $list) {
            foreach ($this->matching_rules($email, $list) as $rule) {
                $html .= html::p('ai-inbox-panel-rule', $this->label('matches' . $list, ['rule' => $rule]) . ' '
                    . $this->panel_button('removerule', ['data-do' => 'unrule', 'data-rule' => $rule], $rule));
            }
        }

        $html .= $this->radios('choice', 'choicelegend', [
            'track' => $this->label('choicetrack'),
            'skip' => $this->label('choiceskip'),
        ]);
        $sender = $this->address($email['sender']);
        $options = ['llm' => $this->label('similarllm')];
        if ($sender !== '' && strpos($sender, '|') === false) {
            $input = new html_inputfield(['name' => 'words', 'type' => 'text', 'maxlength' => 200, 'aria-label' => $this->gettext('similarwordslabel')]);
            $options['words'] = $this->label('similarwords', ['sender' => $sender]);
            $options['sender'] = $this->label('similarsender', ['sender' => $sender]);
        }
        $html .= $this->radios('how', 'similarlegend', $options, isset($input) ? ['words' => $input->show($this->suggest_words($subject))] : []);
        return $html . html::p(['class' => 'ai-inbox-panel-count', 'role' => 'status'], '');
    }

    /** @param array $after HTML to show below some of the options */
    private function radios($name, $legend, $options, $after = [])
    {
        $html = html::tag('legend', null, $this->label($legend));
        foreach ($options as $value => $label) {
            $attrs = ['type' => 'radio', 'name' => $name, 'value' => $value];
            if ($value === key($options)) {
                $attrs['checked'] = 'checked';
            }
            $html .= html::label(null, html::tag('input', $attrs) . ' ' . $label) . ($after[$value] ?? '');
        }
        return html::tag('fieldset', null, $html);
    }

    private function subject($email)
    {
        return trim((string) $email['subject']) !== '' ? $email['subject'] : rcube::get_instance()->gettext('nosubject');
    }

    private function panel_button($label, $attrs, $of)
    {
        return html::tag('button', $attrs + ['type' => 'button', 'aria-label' => $this->gettext($label) . ': ' . $of], $this->label($label));
    }

    // --- Preferences

    /**
     * What the user has set. Anything missing is up to the worker.
     */
    private function settings()
    {
        return (array) (rcube::get_instance()->user->get_prefs()['ai_inbox_settings'] ?? []);
    }

    private function save_settings($settings)
    {
        return rcube::get_instance()->user->save_prefs(['ai_inbox_settings' => $settings], true);
    }

    private function watched_folders()
    {
        return $this->settings()['folders'] ?? $this->scanned_folders();
    }

    private function can_watch($folder)
    {
        return in_array($folder, $this->watchable_folders(), true);
    }

    /** @return string 'always', 'never' or '' */
    private function sender_rule($sender)
    {
        $settings = $this->settings();
        foreach (['always', 'never'] as $list) {
            if ($sender !== '' && in_array($sender, array_map('strtolower', $settings[$list] ?? []), true)) {
                return $list;
            }
        }
        return '';
    }

    /**
     * @param string $text What the rule looks for, such as a sender
     * @param string $rule 'always', 'never', or '' to remove it
     */
    private function set_rule($text, $rule)
    {
        $settings = $this->settings();
        foreach (['always', 'never'] as $list) {
            $rules = array_filter($settings[$list] ?? [], function ($other) use ($text) {
                return mb_strtolower($other) !== mb_strtolower($text);
            });
            if ($list === $rule) {
                $rules[] = $text;
            }
            $settings[$list] = array_values($rules);
        }
        return $this->save_settings($settings);
    }

    public function preferences_section($args)
    {
        if ($this->widget_allowed() && $this->has_triage()) {
            $args['list']['ai_inbox'] = ['id' => 'ai_inbox', 'section' => $this->label('title')];
        }
        return $args;
    }

    public function preferences_form($args)
    {
        if ($args['section'] !== 'ai_inbox' || !$this->widget_allowed()) {
            return $args;
        }
        if ($args['current'] !== 'ai_inbox') {
            // Only the list of sections is wanted, which leaves out empty ones
            $args['blocks']['folders'] = ['name' => '', 'content' => ' '];
            return $args;
        }

        $settings = $this->settings();
        $args['blocks']['folders'] = ['name' => $this->label('watchedfolders'), 'options' => [
            'help' => ['content' => $this->help('foldershelp')],
        ]];
        $watched = $this->watched_folders();
        foreach ($this->watchable_folders() as $i => $folder) {
            $id = "ai-inbox-folder-$i";
            $checkbox = new html_checkbox(['name' => '_ai_inbox_folders[]', 'id' => $id, 'value' => $folder]);
            $args['blocks']['folders']['options'][$id] = [
                'title' => html::label($id, $this->esc($folder)),
                'content' => $checkbox->show(in_array($folder, $watched, true) ? $folder : null),
            ];
        }

        $options = [];
        foreach (self::CHOICES as $name => $choices) {
            $id = "ai-inbox-$name";
            $select = new html_select(['name' => "_ai_inbox_$name", 'id' => $id]);
            foreach ($choices as $choice) {
                $select->add($this->gettext($name . $choice), $choice);
            }
            $options[$name] = [
                'title' => html::label($id, $this->label($name)),
                'content' => $select->show($settings[$name] ?? $choices[0]),
            ];
        }
        $args['blocks']['triage'] = ['name' => $this->label('whattotrack'), 'options' => $options];

        $options = ['help' => ['content' => $this->help('ruleshelp')]];
        foreach (['always', 'never', 'instructions'] as $name) {
            $id = "ai-inbox-$name";
            $input = new html_textarea(['name' => "_ai_inbox_$name", 'id' => $id, 'rows' => 4, 'cols' => 60]);
            $value = $settings[$name] ?? '';
            $options[$name] = [
                'title' => html::label($id, $this->label('rules' . $name)),
                'content' => $input->show(is_array($value) ? implode("\n", $value) : $value),
            ];
        }
        $options['instructionshelp'] = ['content' => $this->help('instructionshelp')];
        $args['blocks']['rules'] = ['name' => $this->label('yourrules'), 'options' => $options];

        $args['blocks']['learned'] = ['name' => $this->label('learned'), 'options' => [
            'help' => ['content' => $this->help('learnedhelp')],
            'list' => ['content' => $this->render_learned()],
        ]];

        $id = 'ai-inbox-hide-skipped';
        $checkbox = new html_checkbox(['name' => '_ai_inbox_hide_skipped', 'id' => $id, 'value' => 1]);
        $args['blocks']['display'] = ['name' => $this->label('display'), 'options' => [
            'hideskipped' => [
                'title' => html::label($id, $this->label('hideskipped')),
                'content' => $checkbox->show($this->skipped_hidden() ? 1 : null),
            ],
            'help' => ['content' => $this->help('hideskippedhelp')],
        ]];
        return $args;
    }

    public function preferences_save($args)
    {
        if ($args['section'] !== 'ai_inbox' || !$this->widget_allowed() || !$this->has_triage()) {
            return $args;
        }

        $settings = $this->settings();
        $folders = (array) rcube_utils::get_input_value('_ai_inbox_folders', rcube_utils::INPUT_POST);
        // Watching nothing would only look like a worker that finds nothing
        $settings['folders'] = array_values(array_intersect($this->watchable_folders(), $folders)) ?: ['INBOX'];
        foreach (self::CHOICES as $name => $choices) {
            $choice = rcube_utils::get_input_string("_ai_inbox_$name", rcube_utils::INPUT_POST);
            $settings[$name] = in_array($choice, $choices, true) ? $choice : $choices[0];
        }
        foreach (['always', 'never'] as $name) {
            // Allow HTML, or Roundcube would drop addresses in angle brackets
            $lines = preg_split('/\R/u', rcube_utils::get_input_string("_ai_inbox_$name", rcube_utils::INPUT_POST, true)) ?: [];
            $settings[$name] = array_slice(array_values(array_unique(array_filter(array_map('trim', $lines), 'strlen'))), 0, self::RULES);
        }
        $text = trim(rcube_utils::get_input_string('_ai_inbox_instructions', rcube_utils::INPUT_POST, true));
        $settings['instructions'] = mb_substr($text, 0, 2000);

        $args['prefs']['ai_inbox_settings'] = $settings;
        // Not one of the settings above, as it is no business of the worker's
        $args['prefs']['ai_inbox_hide_skipped'] = (bool) rcube_utils::get_input_string('_ai_inbox_hide_skipped', rcube_utils::INPUT_POST);
        return $args;
    }

    private function render_learned()
    {
        $html = '';
        foreach ($this->learned() as $id => $email) {
            $subject = $this->subject($email);
            $html .= html::tag('li', ['data-id' => $id],
                html::span('ai-inbox-learned-choice', $this->label('choice' . $email['decision']))
                . html::div('ai-inbox-learned-email', $this->esc($subject) . html::div('hint', $this->esc($email['sender'])))
                . $this->panel_button('forget', ['class' => 'ai-inbox-forget'], $subject));
        }
        return html::tag('ul', 'ai-inbox-learned', $html)
            . html::p(['class' => 'ai-inbox-learned-none'] + ($html === '' ? [] : ['style' => 'display: none']), $this->label('learnednone'));
    }

    private function help($name)
    {
        return html::p('hint', $this->label($name));
    }

    /**
     * Folders the worker has read so far, in UTF-8.
     */
    private function scanned_folders()
    {
        $db = rcube::get_instance()->get_dbh();
        $result = $db->query('SELECT DISTINCT folder FROM ai_inbox_emails WHERE ' . $this->owner_condition($db));
        $folders = [];
        while ($result && ($row = $db->fetch_assoc($result))) {
            $folders[] = $row['folder'];
        }
        return $folders ?: ['INBOX'];
    }

    /**
     * Folders that can receive new mail, in UTF-8 like the worker's tables.
     */
    private function watchable_folders()
    {
        $rcube = rcube::get_instance();
        $storage = $rcube->get_storage();
        $folders = [];
        foreach ($storage->list_folders() as $folder) {
            $special = array_map([$rcube->config, 'get'], ['drafts_mbox', 'sent_mbox', 'junk_mbox', 'trash_mbox']);
            if (!in_array($folder, $special, true) && !in_array('\\Noselect', $storage->folder_attributes($folder), true)) {
                $folders[] = rcube_charset::convert($folder, 'UTF7-IMAP', RCUBE_CHARSET);
            }
        }
        return $folders;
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
     * Ajax action: tell the script where an email, or an item's email, is now.
     */
    public function locate_item()
    {
        $id = rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);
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
        list($type, $number) = $this->parse_id($id);
        $item = $db->fetch_assoc($db->query(
            $type === 'email'
                ? "SELECT uid AS source_uid, folder AS source_folder FROM ai_inbox_emails WHERE id = ? AND $owner"
                : "SELECT source_uid, source_folder FROM ai_inbox_items WHERE id = ? AND $owner",
            $number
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
        )) ?: $this->example_at((string) $uid, $stored_folder);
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
     * @param array $keep IDs of what to include even if resolved or snoozed: 'item' and 'email' => int[].
     *                    Also 'cleared' => whether to offer Undo for clearing the skipped emails.
     * @param array $show What to show beyond the usual: 'all', 'snoozed', 'review', 'reviewall',
     *                    'skipped' and 'skippedall' => bool
     */
    private function build_widget($keep = [], $show = [])
    {
        $keep += ['item' => [], 'email' => [], 'cleared' => false];
        $items = $this->get_items($keep['item']);
        $snoozed = 0; // hidden ones
        if ($items && empty($show['snoozed'])) {
            $shown = array_filter($items, function ($item) {
                return $item['group'] !== 'snoozed';
            });
            $snoozed = count($items) - count($shown);
            $items = array_values($shown);
        }
        $more = !empty($show['all']) || !$items ? 0 : max(0, count($items) - self::LIMIT);
        if ($more) {
            $items = array_slice($items, 0, self::LIMIT);
        }
        $emails = [];
        foreach (['review', 'skipped'] as $group) {
            if ($group === 'skipped' && $this->skipped_hidden()) {
                $emails[$group] = '';
                continue;
            }
            $open = !empty($show[$group]);
            $cleared = $group === 'skipped' && $keep['cleared'] && isset($_SESSION['ai_inbox_cleared']);
            $found = $this->get_emails($group, $keep['email'], $open, !empty($show[$group . 'all']));
            $emails[$group] = $this->render_emails($group, $found, $open, $cleared);
        }
        return $this->render_items($items, $this->get_last_run(), $more, $snoozed, $emails);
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

        // In the order they are shown: by group, then high priority first, then
        // soonest first and undated last. Ties keep the order of the query.
        $groups = array_flip(self::GROUPS);
        $keys = [];
        foreach ($items as $i => $item) {
            $date = $item['group'] === 'snoozed' ? $item['until'] : $item['due'];
            $keys[] = [$groups[$item['group']], $item['high'] ? 0 : 1, $date ? $date->format('Y-m-d') : '9999-99-99', $i];
        }
        array_multisort($keys, $items);
        return $items;
    }

    /**
     * Add 'due' (date or null) and 'group' to an item. The group follows from
     * the due date and the user's own "today", so it stays right between worker
     * runs. Items without a date keep the bucket the worker gave them, except
     * that urgent ones don't wait under Other.
     */
    private function with_due_date($item)
    {
        $due = $this->parse_date(substr((string) ($item['due_date'] ?? ''), 0, 10));
        $item['high'] = ($item['priority'] ?? '') === 'high';

        if (!$due) {
            $item['due'] = null;
            // The value may come from an LLM: never drop an item over a bad label
            $bucket = $item['due_bucket'] ?? '';
            $item['group'] = in_array($bucket, ['today', 'tomorrow', 'this_week'], true) ? $bucket : ($item['high'] ? 'today' : 'other');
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

    private function render_items($items, $last_run, $more, $snoozed, $emails)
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
        $body .= $emails['review'];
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

        return $handle . $header . html::div(['class' => 'ai-inbox-body'], $body . $emails['skipped']);
    }

    /**
     * A button with the number of emails, and the emails if it is open.
     */
    private function render_emails($group, $found, $open, $cleared)
    {
        $html = '';
        if ($found['count'] || $found['emails']) {
            $html = html::tag('button', [
                'type' => 'button',
                'class' => 'ai-inbox-more',
                'data-show' => $group,
                'aria-expanded' => $open ? 'true' : 'false',
            ], $this->label('show' . $group, ['n' => $found['count']]));
        }
        if ($cleared || ($group === 'skipped' && $open && $found['count'])) {
            $html .= $this->render_clear($found, $cleared);
        }
        if ($found['emails']) {
            $html .= html::tag('ul', ['class' => 'ai-inbox-list'], implode('', array_map([$this, 'render_email'], $found['emails'])));
            if ($found['more'] > 0) {
                $html .= html::tag(
                    'button',
                    ['type' => 'button', 'class' => 'ai-inbox-more', 'data-show' => $group . 'all'],
                    $this->label('showmore', ['n' => $found['more']])
                );
            }
        }
        return $html === '' ? '' : html::div(['class' => 'ai-inbox-section ai-inbox-emails ai-inbox-' . $group], $html);
    }

    /**
     * "Clear list", which becomes a note with Undo. It works like an item.
     */
    private function render_clear($found, $cleared)
    {
        $of = $this->gettext(['name' => 'showskipped', 'vars' => ['n' => $found['count']]]);
        return html::div(
            ['class' => 'ai-inbox-item' . ($cleared ? ' resolved' : ''), 'data-id' => 'skipped'] + ($cleared ? ['data-state' => 'cleared'] : []),
            html::span(['class' => 'ai-inbox-item-note'], $cleared ? $this->label('notecleared') : '')
            . html::div(
                ['class' => 'ai-inbox-item-actions'],
                $this->button('clearlist', ['data-status' => 'cleared', 'data-until' => $found['last']], $of)
                . $this->button('undo', ['data-status' => 'active'], $this->gettext('clearlist'))
            )
        );
    }

    private function render_email($email)
    {
        $subject = trim((string) $email['subject']) !== '' ? $email['subject'] : rcube::get_instance()->gettext('nosubject');
        $attrs = ['class' => 'ai-inbox-item', 'data-id' => 'e' . (int) $email['id'], 'data-uid' => $email['uid']];
        if ($email['state']) {
            $attrs['class'] .= ' resolved';
            $attrs['data-state'] = $email['state'];
        }
        $buttons = $this->button('track', ['data-status' => 'track', 'title' => $this->gettext('trackhint')], $subject);
        if ($email['decision'] === 'review') {
            $buttons .= $this->button('skip', ['data-status' => 'skip', 'title' => $this->gettext('skiphint')], $subject)
                . $this->button('dismiss', ['data-status' => 'dismiss', 'title' => $this->gettext('dismisshint')], $subject);
        }
        if ($this->address($email['sender']) !== '') {
            $buttons .= $this->button('alwayssender', ['data-status' => 'always'], $subject)
                . $this->button('neversender', ['data-status' => 'never'], $subject);
        }

        return html::tag(
            'li',
            $attrs,
            ($email['priority'] === 'high' ? html::span(['class' => 'ai-inbox-high'], $this->label('highpriority')) : '')
            . html::tag('button', ['type' => 'button', 'class' => 'ai-inbox-item-title'], $this->esc($subject))
            . html::span(['class' => 'ai-inbox-item-desc'], $this->esc($email['sender']))
            . (trim((string) $email['reason']) !== '' ? html::span(['class' => 'ai-inbox-item-source'], $this->esc($email['reason'])) : '')
            . html::span(['class' => 'ai-inbox-item-note'], $email['state'] ? $this->esc($this->email_note($email['state'], $email)) : '')
            . html::div(['class' => 'ai-inbox-item-actions'], $buttons . $this->button('undo', ['data-status' => 'active'], $subject))
        );
    }

    /**
     * @param string $of What it is for, for screen readers
     */
    private function button($label, $attrs, $of)
    {
        $attrs += ['type' => 'button', 'class' => 'ai-inbox-action', 'aria-label' => $this->gettext($label) . ': ' . $of];
        return html::tag('button', $attrs, $this->label($label));
    }

    private function render_item($item)
    {
        $attrs = ['class' => 'ai-inbox-item', 'data-id' => (int) $item['id']];
        if ($item['status'] !== 'active' || $item['until']) {
            $attrs['class'] .= ' resolved';
        }
        $email = $item['status'] === 'cancelled' ? $this->source_email($item['id']) : null;
        $unlike = $email && $email['user_decision'] === 'skip';
        if ($item['status'] !== 'active') {
            $attrs['data-state'] = $unlike ? 'unlike' : $item['status'];
        }
        $title = ['class' => 'ai-inbox-item-title'];
        if (!empty($item['source_uid'])) {
            $attrs['data-uid'] = $item['source_uid'];
            $title['type'] = 'button';
        }

        $html = html::tag(isset($title['type']) ? 'button' : 'span', $title, $this->esc($item['title']));
        if ($item['high']) {
            $html = html::span(['class' => 'ai-inbox-high'], $this->label('highpriority')) . $html;
        }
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
        $html .= html::span(['class' => 'ai-inbox-item-note'], $this->esc(
            $item['until'] ? $this->snooze_note($item['until']) : ($unlike ? $this->email_note('unlike', $email) : '')
        ));

        return html::tag('li', $attrs, $html . $this->item_buttons($item));
    }

    /**
     * The script shows Undo in place of the others once an item is resolved or
     * snoozed, and the snooze choices once Snooze is clicked.
     */
    private function item_buttons($item)
    {
        $button = function ($label, $attrs) use ($item) {
            return $this->button($label, $attrs, $item['title']);
        };
        $day = function ($days) {
            return $this->parse_date($this->today())->modify("+$days days")->format('Y-m-d');
        };

        return html::div(
            ['class' => 'ai-inbox-item-actions'],
            $button('done', ['data-status' => 'completed'])
            // Dismiss is last here and under Needs review
            . $button('snooze', ['data-snooze' => 'toggle', 'aria-expanded' => 'false'])
            . $button('dismiss', ['data-status' => 'cancelled'])
            . (!empty($item['source_uid']) && $this->has_triage() ? $button('skipsimilar', ['data-status' => 'unlike']) : '')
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
