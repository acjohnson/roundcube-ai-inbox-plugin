<?php

/**
 * AI Inbox plugin for Roundcube
 *
 * Displays LLM-generated action items in the sidebar.
 * Data is populated by an external Python worker.
 *
 * @author Aaron Johnson
 */

class ai_inbox extends rcube_plugin
{
    // Only load on the mail task (the mailbox view).
    public $task = 'mail';

    // Replaced with git short hash at Docker build time.
    const VERSION = '__BUILD_HASH__';

    public function init()
    {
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

        $widget = $this->build_widget();
        $args['content'] = $this->inject_after_div($args['content'], 'folderlist-content', $widget);

        return $args;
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

    private function get_items()
    {
        $db = rcube::get_instance()->db;
        $result = $db->query(
            "SELECT id, title, description, due_bucket, status, source_uid, source_folder, source_subject, updated_at
             FROM ai_inbox_items
             WHERE status = 'active'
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

        $items = [];
        while ($row = $db->fetch_assoc($result)) {
            $items[] = $row;
        }
        return $items;
    }

    private function get_last_run()
    {
        $db = rcube::get_instance()->db;
        $result = $db->query(
            "SELECT finished_at, emails_processed, error FROM ai_inbox_runs ORDER BY started_at DESC LIMIT 1"
        );
        $row = $db->fetch_assoc($result);
        return $row === false ? null : $row;
    }

    private function render_items($items, $last_run)
    {
        $resizeHandle = html::div(['class' => 'ai-inbox-resize-handle']);

        $header = html::div(
            ['class' => 'ai-inbox-header'],
            html::span(['class' => 'ai-inbox-title'], 'AI Inbox')
            . html::span(
                ['class' => 'ai-inbox-header-right'],
                (self::VERSION !== '' ? html::span(['class' => 'ai-inbox-version', 'title' => 'Plugin version'], self::VERSION) : '')
                . ($last_run && $last_run['finished_at']
                    ? html::span(['class' => 'ai-inbox-updated'], $this->relative_time($last_run['finished_at']))
                    : '')
                . html::span(['class' => 'ai-inbox-toggle', 'title' => 'Collapse/Expand'], '▾')
            )
        );

        if (empty($items)) {
            return $resizeHandle . $header . html::div(['class' => 'ai-inbox-body'], html::div(['class' => 'ai-inbox-empty'], 'No action items'));
        }

        $buckets = ['today' => 'Today', 'tomorrow' => 'Tomorrow', 'this_week' => 'This Week', 'other' => 'Other'];
        $grouped = [];
        foreach ($items as $item) {
            $bucket = $item['due_bucket'] ?? 'other';
            if (!isset($grouped[$bucket])) {
                $grouped[$bucket] = [];
            }
            $grouped[$bucket][] = $item;
        }

        $body = '';
        foreach ($buckets as $key => $label) {
            if (empty($grouped[$key])) {
                continue;
            }

            $list = '';
            foreach ($grouped[$key] as $item) {
                $attrs = ['class' => 'ai-inbox-item', 'data-id' => (int) $item['id']];
                if (!empty($item['source_uid'])) {
                    $attrs['data-uid'] = $item['source_uid'];
                }
                if (!empty($item['source_folder'])) {
                    $attrs['data-folder'] = $item['source_folder'];
                }

                $list .= html::tag(
                    'li',
                    $attrs,
                    html::span(['class' => 'ai-inbox-item-title'], $this->esc($item['title']))
                    . (!empty($item['description'])
                        ? html::span(['class' => 'ai-inbox-item-desc'], $this->esc($item['description']))
                        : '')
                    . (!empty($item['source_subject'])
                        ? html::span(['class' => 'ai-inbox-item-source'], $this->esc($item['source_subject']))
                        : '')
                );
            }

            $body .= html::div(
                ['class' => 'ai-inbox-section'],
                html::div(['class' => 'ai-inbox-section-title'], $this->esc($label))
                . html::tag('ul', ['class' => 'ai-inbox-list'], $list)
            );
        }

        return $resizeHandle . $header . html::div(['class' => 'ai-inbox-body'], $body);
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
