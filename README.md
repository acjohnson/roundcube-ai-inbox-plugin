# AI Inbox for Roundcube

A Roundcube plugin that displays LLM-generated action items in the sidebar. Items are extracted from your email by an external Python worker and grouped by urgency (Overdue, Today, Tomorrow, This Week, Other).

## How It Works

1. An external Python worker periodically scans your mailbox, uses an LLM to extract actionable items, and writes them to the Roundcube database.
2. This plugin reads those items and renders them in the Roundcube sidebar, grouped by due date. You can mark items done or dismiss them.

## Requirements

- PHP >= 7.4
- Roundcube >= 1.5
- A worker that populates the `ai_inbox_items` and `ai_inbox_runs` tables, such as [roundcube-ai-inbox](https://github.com/acjohnson/roundcube-ai-inbox)

## Installation

### Via Composer

The package isn't on Packagist, so add this repository first. Run both commands from the Roundcube root directory:

```bash
composer config repositories.ai_inbox vcs https://github.com/acjohnson/roundcube-ai-inbox-plugin
composer require acjohnson/ai_inbox:dev-master
```

### Manual

1. Clone this repository into your Roundcube `plugins/` directory:
   ```bash
   git clone https://github.com/acjohnson/roundcube-ai-inbox-plugin.git plugins/ai_inbox
   ```
2. Enable the plugin in `config/config.inc.php`:
   ```php
   $config['plugins'] = array_merge($config['plugins'], ['ai_inbox']);
   ```

## Configuration

Action items summarise private email, so each user sees only their own. With an up-to-date worker there is nothing to configure.

To change who sees items, copy `config.inc.php.dist` to `config.inc.php` in the plugin directory (on the Roundcube server, not the worker) and set `ai_inbox_single_user`:

| Value | Mode | Who sees items |
|-------|------|----------------|
| `null` (default) | Per-user | Each user sees only rows with their own `user_id`. |
| `'someone@example.com'` | Single-user | That user sees every row. The widget is hidden from everyone else. The value must match `username` in Roundcube's `users` table exactly. |

The [roundcube-ai-inbox](https://github.com/acjohnson/roundcube-ai-inbox) worker records each item's owner. To serve several users, run one worker per mailbox.

Single-user mode is only for workers that don't write `user_id`.

You can also set this option in Roundcube's own `config/config.inc.php`, or with the environment variable `ROUNDCUBE_AI_INBOX_SINGLE_USER`.

### Upgrading from a version without `user_id`

Existing rows have no owner, and per-user mode won't show them. Upgrade the worker first:

1. Upgrade the worker and assign the existing rows to your user, following its [upgrade notes](https://github.com/acjohnson/roundcube-ai-inbox#upgrading). The old plugin keeps working meanwhile.
2. Check that rows in `ai_inbox_items` have a `user_id`.
3. Upgrade the plugin. It needs no configuration.

## Database Schema

The worker creates and fills these tables, in the same database as Roundcube. The plugin uses the columns listed here, and only ever changes `status`.

It also saves each user's current timezone as `ai_inbox_timezone` in their Roundcube preferences (`users.preferences`), so that a worker can use it.

### `ai_inbox_items`

| Column | Type | Description |
|--------|------|-------------|
| `id` | INT (PK) | Unique identifier |
| `user_id` | INT UNSIGNED | Owner: `user_id` in Roundcube's `users` table. Per-user mode only. |
| `title` | TEXT | Short action item title |
| `description` | TEXT | Optional longer description |
| `due_date` | DATE | Optional. When set, it decides the group, using the user's Roundcube timezone. |
| `due_bucket` | VARCHAR | Group for items without a `due_date`: `today`, `tomorrow`, `this_week` or `other`. Anything else is shown under Other. |
| `status` | VARCHAR | Only `active` items are shown. Done sets `completed`, Dismiss sets `cancelled`, and Undo sets `active`. |
| `source_uid` | VARCHAR | IMAP UID of the source email. Items without one aren't clickable. |
| `source_folder` | VARCHAR | Folder of the source email, in UTF-8. Defaults to `INBOX`. |
| `source_subject` | TEXT | Subject line of the source email |
| `updated_at` | DATETIME | Last update timestamp |

### `ai_inbox_runs`

| Column | Type | Description |
|--------|------|-------------|
| `id` | INT (PK) | Unique identifier |
| `user_id` | INT UNSIGNED | Whose mailbox the run processed. Per-user mode only. |
| `started_at` | DATETIME | When the worker run started |
| `finished_at` | DATETIME | When the worker run finished, `NULL` while running |
| `error` | TEXT | Error message if the run failed |

### `ai_inbox_emails`

Optional. Used to find an email that was moved after the worker processed it. The plugin looks through all folders, and only opens an email whose sent time, sender and subject all match.

| Column | Type | Description |
|--------|------|-------------|
| `user_id` | INT UNSIGNED | Whose mailbox it is. Per-user mode only. |
| `uid`, `folder` | VARCHAR | Where the email was, as in `source_uid` and `source_folder` |
| `subject`, `sender` | TEXT | Decoded `Subject` and `From` headers |
| `date` | DATETIME | Time in the `Date` header as written, not converted to another timezone |

## Sidebar Output

The widget appears below the folder list in the sidebar and shows:

- A header with the last run timestamp (e.g. "2h ago")
- Items grouped into sections: **Overdue** (before today), **Today**, **Tomorrow**, **This Week** (the next 7 days), **Other**
- Each item displays its title, optional description, due date, and source email subject
- Clicking an item shows its source email in the preview pane, or as a full page if the pane is off. The message list stays as it is.
- If the email isn't in the list you're viewing, the toolbar's Delete, Move, Mark and Forward are disabled. Open the email in a new window to use them.
- **Done** and **Dismiss** resolve an item. **Undo** is available until the page is reloaded.

### Messages

| Message | Meaning |
|---------|---------|
| No updates yet | The worker hasn't finished a run for this user |
| Last update failed | The latest run ended with an error. See `ai_inbox_runs.error`. |
| Could not find this email | It was deleted, or it was moved and can't be identified (see [`ai_inbox_emails`](#ai_inbox_emails)) |
| Could not load action items | The database query failed, for example because a table or `user_id` is missing. See Roundcube's error log. |
| Could not check the last update | Same, for the `ai_inbox_runs` table |

## Development

The tests run the plugin against real Roundcube source code, so you need a checkout of it. No mail server or Roundcube setup is required.

```bash
git clone --depth 1 -b release-1.6 https://github.com/roundcube/roundcubemail.git /tmp/roundcube
export ROUNDCUBE_DIR=/tmp/roundcube

phpunit                  # PHPUnit 9.6, needs the pdo_sqlite extension
npm install && npm test  # needs Node 22.22 or 24.15 and up
```

If the plugin is already in a Roundcube install's `plugins/` directory, you can leave out `ROUNDCUBE_DIR`. The PHP tests print a few database errors on purpose.

## License

[MIT](LICENSE)
