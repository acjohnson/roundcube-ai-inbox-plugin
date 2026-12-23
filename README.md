# AI Inbox for Roundcube

A Roundcube plugin that displays LLM-generated action items in the sidebar. Items are extracted from your email by an external Python worker and grouped by urgency (Today, Tomorrow, This Week, Other).

## How It Works

1. An external Python worker periodically scans your mailbox, uses an LLM to extract actionable items, and writes them to the Roundcube database.
2. This plugin reads those items and renders them in the Roundcube sidebar, grouped by due date bucket.

## Requirements

- PHP >= 7.4
- Roundcube >= 1.5
- A Python worker that populates the `ai_inbox_items` and `ai_inbox_runs` tables

## Database Schema

The plugin expects the following tables in the Roundcube database:

### `ai_inbox_items`

| Column | Type | Description |
|--------|------|-------------|
| `id` | INT (PK) | Unique identifier |
| `title` | VARCHAR | Short action item title |
| `description` | TEXT | Optional longer description |
| `due_bucket` | ENUM | One of: `today`, `tomorrow`, `this_week`, `other` |
| `status` | VARCHAR | `active` or `done` |
| `source_subject` | VARCHAR | Subject line of the source email |
| `updated_at` | DATETIME | Last update timestamp |

### `ai_inbox_runs`

| Column | Type | Description |
|--------|------|-------------|
| `id` | INT (PK) | Unique identifier |
| `started_at` | DATETIME | When the worker run started |
| `finished_at` | DATETIME | When the worker run finished |
| `emails_processed` | INT | Number of emails processed |
| `error` | TEXT | Error message if the run failed |

## Installation

### Via Composer (Roundcube plugin installer)

```bash
cd /path/to/roundcube/plugins
composer require acjohnson/ai_inbox
```

### Manual

1. Clone or copy this repository into your Roundcube `plugins/` directory:
   ```bash
   git clone https://github.com/acjohnson/roundcube-ai-inbox-plugin.git plugins/ai_inbox
   ```
2. Enable the plugin in `config/config.inc.php`:
   ```php
   $config['plugins'] = array_merge($config['plugins'], ['ai_inbox']);
   ```
3. Ensure the database tables exist (see schema above).

## Configuration

No additional plugin configuration is required. The plugin reads directly from the shared Roundcube database.

## Sidebar Output

The widget appears below the folder list in the sidebar and shows:

- A header with the last run timestamp (e.g. "2h ago")
- Items grouped into sections: **Today**, **Tomorrow**, **This Week**, **Other**
- Each item displays its title, optional description, and source email subject

## License

[MIT](LICENSE)
