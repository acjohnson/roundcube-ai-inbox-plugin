# AI Inbox for Roundcube

A Roundcube plugin that shows a to-do list made from your email, right below the folder list. An LLM finds the action items, and the plugin groups them by when they're due.

![AI Inbox in Roundcube's dark mode: an email to review and action items grouped by due date below the folder list, with one item's source email open in the reader pane](docs/screenshot-dark.png)

## How It Works

A separate worker finds the items, and the plugin lets you manage them:

1. The worker, such as [roundcube-ai-inbox](https://github.com/acjohnson/roundcube-ai-inbox), regularly scans your mailbox, uses an LLM to extract action items, and writes them to the Roundcube database.
2. This plugin shows them in the sidebar. It also saves your choices, which the worker uses for later emails.

## Using the Widget

- **Groups:** items are listed under **Overdue**, **Today**, **Tomorrow**, **This Week** (the next 7 days) and **Other**, going by your Roundcube timezone. High priority items come first in their group.
- **Open the source email:** click an item to show its email in the preview pane, or as a full page if the pane is off. This also works for an email that was moved to another folder. The message list stays as it is, and the toolbar (Reply, Forward, Delete and so on) acts on the email shown.
- **Resolve an item:** click **Done** or **Dismiss**. The item stays crossed out for at least 5 minutes, so that you can **Undo** it, and goes away with the next update. Reloading the page removes it right away.
- **Let items update themselves:** when a later email changes, cancels or resolves something, the worker updates or closes its item. An alert that resolves, for example, usually disappears from the list by itself.
- **Snooze an item:** click **Snooze** and pick tomorrow, a week from now, or a date. The item is hidden until then. **Show snoozed** at the end of the list shows it early, with **Undo** to bring it back.
- **Review unsure emails:** when the LLM can't decide about an email, it appears under **Needs review**. Click **Track** to add it to your items or **Skip** to leave it out. Both teach the LLM to treat similar emails the same way, and you can then make the choice a rule for everything from that sender. If neither fits, **Dismiss** only takes the email off the list.
- **Check what was skipped:** **Skipped emails** at the end lists the last 14 days, each with the LLM's reason. **Track** adds one to your items. This is a log, so you don't have to go through it. **Clear list** hides what is there so far, so that you only see what is skipped from then on. No email is deleted.
- **Teach the LLM:** the worker gives the LLM your latest **Track** and **Skip** choices as examples. Dismissing an item teaches nothing by itself. If it shouldn't have been there, click **Skip similar emails** after **Dismiss**. To see what the LLM has learned from you, or make it forget something, go to the [preferences](#preferences).
- **Track an email it missed:** select or open the email and click **AI Inbox** in the toolbar. This shows whether the email was checked and why it was skipped. Choose **Track** or **Skip**, and what else that is for: whatever the LLM finds similar, emails from this sender with certain words in the subject, or everything from this sender. For the last two, you see how many recent emails match before you save the rule. If you have decided on the email before, **Forget my choice** takes that back. If the [contextmenu](https://github.com/johndoh/roundcube-contextmenu) plugin is installed, **AI Inbox** is also there when you right-click an email in the list.
- **Resize or collapse:** drag the top edge to change the height, or click the header to collapse the widget. Your browser remembers both.
- **Use the keyboard:** reach everything with Tab. Enter opens an email or collapses the widget, and the up and down arrows change the height when the top edge is focused.
- **See new items:** the list updates whenever Roundcube checks for new mail, or when you click its Refresh button. How often it checks is set under Settings > Preferences > User Interface. The header shows when the worker last ran, such as "2h ago".
- **Long lists:** the 50 most urgent items are shown first. Click **Show more** at the end for the rest.

## Requirements

- PHP >= 7.4
- Roundcube >= 1.5
- The [roundcube-ai-inbox](https://github.com/acjohnson/roundcube-ai-inbox) worker, or another one that fills the [tables below](#database-schema)

## Installation

### Via Composer

The package isn't on Packagist, so add this repository first. Run both commands from the Roundcube root directory:

```bash
composer config repositories.ai_inbox vcs https://github.com/acjohnson/roundcube-ai-inbox-plugin
composer require acjohnson/ai_inbox:dev-master
```

### Manual

1. From the Roundcube root directory, clone this repository into `plugins/ai_inbox`:
   ```bash
   git clone https://github.com/acjohnson/roundcube-ai-inbox-plugin.git plugins/ai_inbox
   ```
2. Add `ai_inbox` to the plugin list in `config/config.inc.php`, keeping the plugins you already have:
   ```php
   $config['plugins'] = ['archive', 'zipdownload', 'ai_inbox'];
   ```

### Updating

Run `git pull` in `plugins/ai_inbox`, or `composer update acjohnson/ai_inbox` if you used Composer. Then hard-refresh Roundcube in your browser. If your version is from before items had a `user_id`, see [below](#upgrading-from-a-version-without-user_id) first.

## Preferences

Under **Settings > Preferences > AI Inbox**, each user can choose:

- **Folders to watch:** if a filter moves emails out of the inbox, select the folder it moves them to. Keep the inbox selected too, because only selected folders are checked. The worker starts a newly added folder with recent emails only (the last 7 days by default).
- **What to track:** which monitoring alerts and failed builds to track, and what to do when the LLM is unsure.
- **Your rules:** senders or subjects to always or never track, and instructions for the LLM in your own words.
- **What the LLM has learned from you:** your latest Track and Skip choices, up to 30, which the worker gives the LLM as examples. **Forget** removes one, and takes the email off your list if your choice put it there. Rules aren't listed here, because they are under **Your rules**.
- **Display:** hide the Skipped emails list once you trust the results. Nothing else changes, and you can show it again at any time.

Rules always apply, while the LLM usually follows instructions. For example:

| Field | Example | Effect |
|-------|---------|--------|
| Always track | `billing@example.com` | Tracks emails with this address in the sender or subject |
| Never track | `github.com \| dependabot` | Skips emails with `github.com` in the sender and `dependabot` in the subject |
| Instructions for the LLM | `Skip stock price alerts unless an order failed.` | Guides the LLM on emails that no rule matches |

Changes to what is tracked apply to emails the worker checks from then on. This section, the AI Inbox toolbar button, Needs review and Skipped emails appear once the worker saves its [decisions](#ai_inbox_emails). With an older worker, the rest of the widget works as before.

## Configuration

Action items summarise private email, so each user sees only their own. With an up-to-date worker there is nothing to configure.

To change who sees items, copy `config.inc.php.dist` to `config.inc.php` in the plugin directory (on the Roundcube server, not the worker) and set `ai_inbox_single_user`:

| Value | Mode | Who sees items |
|-------|------|----------------|
| `null` (default) | Per-user | Each user sees only rows with their own `user_id`. |
| `'someone@example.com'` | Single-user | That user sees every row. The widget is hidden from everyone else. The value must match `username` in Roundcube's `users` table exactly. |

Single-user mode is only for workers that don't write `user_id`. The roundcube-ai-inbox worker does. To serve several users, run one worker per mailbox.

You can also set this option in Roundcube's own `config/config.inc.php`, or with the environment variable `ROUNDCUBE_AI_INBOX_SINGLE_USER`.

### Upgrading from a version without `user_id`

Existing rows have no owner, and per-user mode won't show them. Upgrade the worker first:

1. Upgrade the worker and assign the existing rows to your user, following its [upgrade notes](https://github.com/acjohnson/roundcube-ai-inbox#upgrading). The old plugin keeps working meanwhile.
2. Check that rows in `ai_inbox_items` have a `user_id`.
3. Upgrade the plugin. It needs no configuration.

## Translations

The widget uses each user's Roundcube language when there is a file for it in `localization/`, and English otherwise. To add a language, copy `localization/en_US.inc` to, for example, `de_DE.inc` and translate the texts.

## Troubleshooting

Messages the widget can show:

| Message | Meaning |
|---------|---------|
| No updates yet | The worker hasn't finished a run for this user |
| Last update failed | The latest run ended with an error. See `ai_inbox_runs.error`. |
| Could not find this email | It was deleted, or it was moved and can't be identified (see [`ai_inbox_emails`](#ai_inbox_emails)) |
| Could not load action items | The database query failed, for example because a table or `user_id` is missing. See Roundcube's error log. |
| Could not check the last update | Same, for the `ai_inbox_runs` table |

If an email you expected isn't in the list:

1. Open the email and click **AI Inbox** in the toolbar. It shows whether the email was checked, why it was skipped, and which of your rules match it.
2. Check that its folder is selected under [Preferences](#preferences). If a filter moves the email, that is the folder it ends up in. The AI Inbox window also tells you, and lets you add the folder.
3. Give the worker time. It runs every 15 minutes by default and checks a limited number of emails per run, so a newly added folder can take a few runs.
4. Check the worker's log, which has the decision and reason for every email.

If the widget doesn't appear at all, check these:

- In single-user mode, only the configured user sees it.
- The skin may not have a folder list the plugin recognizes. Roundcube's error log then has a line starting with `ai_inbox: the widget is not shown`.

## Database Schema

The worker creates and fills these tables, in the same database as Roundcube. The plugin uses the columns listed here. It changes `status` and `user_decision`, and adds an item when the user tracks an email.

It also saves six values in each user's Roundcube preferences (`users.preferences`):

- `ai_inbox_timezone`: the user's current timezone, so that a worker can use it.
- `ai_inbox_snoozed`: snoozed items and their dates. Their `status` stays `active`, so a worker can still update or complete them.
- `ai_inbox_cleared`: the highest `id` in `ai_inbox_emails` that the user has cleared from Skipped emails. A worker can ignore it, but new rows must get higher IDs.
- `ai_inbox_hide_skipped`: whether the user hides the Skipped emails list. Of no use to a worker.
- `ai_inbox_examples`: the user's latest decisions (up to 30, newest first) about emails that have no row in `ai_inbox_emails`. Each has `decision` (`track` or `skip`), `sender`, `subject`, `message_id` (may be empty), `uid` and `folder`. A worker should give them to the LLM as examples, like the rows with a `user_decision`. If the user decides again once the email has a row, the plugin removes the entry and only changes the row. The plugin shows the user the latest 30 decisions from both places, half of them `track` and half `skip` if there are enough of both, so a worker should use the same ones.
- `ai_inbox_settings`: an array with what is set under [Preferences](#preferences). A missing key means the user hasn't chosen, so the worker's own default applies.

| Key in `ai_inbox_settings` | Value |
|-----|-------|
| `folders` | List of folder names, in UTF-8 |
| `alerts` | `all`, `warning`, `critical` or `none` |
| `ci` | `main`, `all` or `none` |
| `unsure` | `review`, `track` or `skip` |
| `always`, `never` | Lists of rules. A rule is text to find in the sender or subject, ignoring case. In `a \| b`, `a` must be in the sender and `b` in the subject. `always` wins. |
| `instructions` | Text for the LLM |

### `ai_inbox_items`

| Column | Type | Description |
|--------|------|-------------|
| `id` | INT (PK) | Unique identifier |
| `user_id` | INT UNSIGNED | Owner: `user_id` in Roundcube's `users` table. Per-user mode only. |
| `title` | TEXT | Short action item title |
| `description` | TEXT | Optional longer description |
| `due_date` | DATE | Optional. When set, it decides the group, using the user's Roundcube timezone. |
| `due_bucket` | VARCHAR | Group for items without a `due_date`: `today`, `tomorrow`, `this_week` or `other`. Anything else is shown under Other. |
| `priority` | VARCHAR | Optional column. `high` items come first in their group, and under Today if they have no date. |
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

Optional. Used to find an email that was moved after the worker processed it. The plugin looks through all folders for the same `message_id`. If the table or the email has none, the sent time, sender and subject must all match instead.

| Column | Type | Description |
|--------|------|-------------|
| `user_id` | INT UNSIGNED | Whose mailbox it is. Per-user mode only. |
| `uid`, `folder` | VARCHAR | Where the email was, as in `source_uid` and `source_folder` |
| `subject`, `sender` | TEXT | Decoded `Subject` and `From` headers |
| `date` | DATETIME | Time in the `Date` header as written, not converted to another timezone |
| `message_id` | VARCHAR or TEXT | Optional column. `Message-ID` header, including the angle brackets. |

These columns are optional too, but only work together:

| Column | Type | Description |
|--------|------|-------------|
| `id` | INT (PK) | Unique identifier |
| `processed_at` | DATETIME | When the worker checked the email |
| `decision` | VARCHAR | `track`, `skip` or `review`. Anything else isn't listed: the roundcube-ai-inbox worker uses `duplicate` for a second copy of an email, such as one that was moved. |
| `reason` | TEXT | Why, in a short sentence shown to the user |
| `priority` | VARCHAR | `high`, `normal` or `low` |
| `user_decision` | VARCHAR | Written by the plugin: `track`, `skip`, `dismiss`, or `NULL` if the user hasn't decided. `dismiss` only takes an email off Needs review, so it must not be given to the LLM as an example. A worker should never change it. |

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
