# af_telegram_alerts

Telegram notification bridge companion plugin for Tiny Tiny RSS.

Forwards matched articles (and one-time label catalogs) from TT-RSS filter
rules to an external Telegram bridge service over HTTP(s). The plugin does not
talk to Telegram directly; it POSTs JSON events to a bridge endpoint which
delivers the messages.

## How it works

1. Create a TT-RSS filter that matches the articles you care about and assign
   one or more **labels** to that filter.
2. Tiny Tiny RSS invokes the plugin automatically whenever any filter matches an
   article — no plugin action on the filter is required for delivery.
3. The plugin checks the matched article's labels. An event is sent only when
   the article carries the configured **notify label** — no label, no delivery.
   When sent, the event includes the article's assigned labels along with
   title, description, link, and images.
4. A filter with a **delete** action suppresses the notification entirely.

Articles with no labels assigned are not sent, so at least one label should be assigned before the article reaches the plugin.

## Installation

Checkout the directory into your plugins folder like this (from tt-RSS root directory):

```
$ cd /var/www/ttrss
$ git clone https://github.com/rusak47/ttrss_telegram-alerts.git plugins.local/af_telegram_alerts
```

Then enable it in **Preferences → Plugins** under user plugins.

## Settings

Configure in **Preferences → Telegram Alerts** tab:

| Setting | Default | Description |
|---------|---------|-------------|
| Bridge endpoint URL | `http://telegram-alerts:8080/events` | HTTP(S) URL of the bridge service that accepts JSON events. Expects `202 Accepted` on success. When set via `TG_ALERTS_ENDPOINT`, the field and label are hidden from non-admins; administrators see the endpoint URL and a note that it comes from the env var. |
| Bridge token | _(empty)_ | Bearer token sent as `Authorization: Bearer <token>`. Entered directly in the settings form; no default. When set via `TG_ALERTS_TOKEN`, the token field and label are hidden from non-admins; administrators see a "Set via TG_ALERTS_TOKEN" notice with the value never shown. Leave blank to send without an Authorization header. |
| Sync all labels once | unchecked | One-time: on save, sends a `labels_sync` event with your full label list so the bridge can populate its catalog. The checkbox auto-unchecks after sending. |
| Telegram chat ID | _(empty)_ | Your numeric Telegram user ID (from the bot, e.g. via `/start`). Per-user, always shown (never read from `TG_ALERTS_*` env vars). Whenever the saved value **changes** (empty→value, or value1→value2) on save, the plugin POSTs a one-shot `link` event so the bridge binds this chat to your owner UID. Binding is one-way on the bridge side: first bind wins; a later change does not unbind — it only re-attempts the link when the field was previously empty or the bind was never made. See [Chat binding and the `link` event](#chat-binding-and-the-link-event). |

Environment variables (when set, the corresponding field and label are hidden from non-admins and `save()` won't overwrite them; administrators still see the endpoint value and/or the "Set via ..." notice):

- `TG_ALERTS_ENDPOINT` — bridge endpoint URL (admins see the value; non-admins see nothing)
- `TG_ALERTS_TOKEN` — bridge token (admins see only a notice, never the value; non-admins see nothing)
- `TG_ALERTS_DEBUG` — enable verbose debug logs (article metadata dumps, matched filter lists, full event JSON). Not exposed in the UI; enable via this env var only.

## Basic configuration

1. Open **Preferences → Telegram Alerts**.
2. Set **Bridge endpoint URL** if your bridge is not at the default
   `http://telegram-alerts:8080/events` (e.g. a Docker Compose service name
   or an external host).
4. Choose a **Notify label** and save. Only articles matching that label are
   forwarded.
5. In **Filters**, create rules that assign labels to matching articles.
   Tiny Tiny RSS calls the plugin automatically on every filter match, so
   labelled articles are delivered to the bridge with no further configuration.
   Optionally tick **Sync all labels once** and hit **Save** to seed the bridge
   with your label catalog.

## Token configuration

Enter your Telegram bot token directly in **Bridge token** field in the
settings tab. The token is stored per-user and sent as `Authorization: Bearer <token>`
with every event POST. No file path is required, and users never need to
write tokens to the filesystem. When `TG_ALERTS_TOKEN` is set, the token comes
from the environment and is never shown in the UI (admins see only a notice).

## Debug logging

Enable verbose logs via the `TG_ALERTS_DEBUG` environment variable (accepts
`1/true/yes/on` to enable). There is no UI checkbox — debug output is intended
for server administrators only.

## Event payloads

The plugin POSTs JSON with `Content-Type: application/json`:

`article_labels_matched` (per matched article):

```json
{
  "event": "article_labels_matched",
  "feed_id": 12,
  "owner_uid": 1,
  "article": {
    "guid": "...",
    "guid_hashed": "...",
    "title": "...",
    "description": "...",
    "link": "...",
    "timestamp": "...",
    "imgs": ["https://example.com/full-res.jpg"]
  },
  "labels": ["news", "tech"]
}
```

`labels_sync` (one-time, sent from the settings form):

```json
{
  "event": "labels_sync",
  "owner_uid": 1,
  "available_labels": [
    "{'id': 1, 'caption': 'news', 'fg_color': '', 'bg_color': ''}",
    "{'id': 2, 'caption': 'tech', 'fg_color': '#ff0000', 'bg_color': '#00ff00'}"
  ]
}
```

Each `available_labels` entry is a formatted string with `id`, `caption`,
`fg_color`, and `bg_color` fields. `Labels::get_all()` returns the DB
format directly.

`link` (sent automatically from the settings form when the Telegram chat ID
field changes on save — see [Chat binding](#chat-binding-and-the-link-event)):

```json
{
  "event": "link",
  "chat_id": 123456789,
  "owner_uid": 1
}
```

## Chat binding and the `link` event

This plugin initiates the chat↔owner binding required by the bridge
(https://github.com/rusak47/tt-rss-plugin-bridge-telegram-alerts).

### Telegram chat ID (per-user, always visible)

| Field | Description |
|-------|-------------|
| **Telegram chat ID** | Your numeric Telegram user ID from the bot. Per-user, always shown (never read from `TG_ALERTS_*` env vars). When empty, article delivery events are **not sent**, label syncing is **disabled**, and recovery resend is **skipped**. |

### How it works

1. **Get your chat ID.** Start a chat with the Telegram bot (`/start`) — your
   numeric user ID appears in the first reply or via a `whoami`-style command.
2. **Fill "Telegram chat ID"** in Preferences → Telegram Alerts and save.
3. On save, the plugin POSTs a one-shot `link` event (`chat_id`, `owner_uid`) to the
   bridge. The bridge binds your subscriber row to your TTRSS owner UID if the
   subscriber exists (created by `/start`) and is still unlinked.
4. **Linking is one-way:** the bridge rejects re-linking an already-bound chat
   (HTTP 409). Changing the field does not unbind — it only re-attempts the link
   when the field was previously empty or the bind was never made.
5. **Send link event button** appears under the chat ID field only after a
   successful linking response saved a chat ID. It POSTs
   `backend.php?op=Af_Telegram_Alerts&method=save&relink=1` and re-sends the
   `link` event for the stored chat ID without re-saving other settings.

### Requirements

- All event types (`article_labels_matched`, `labels_sync`, `link`) require a valid
  `tg_chat_id` to be set. Without it, the plugin logs `"No Telegram chat ID configured"`
  and skips the send.
- Label syncing via the checkbox is **hidden** when `tg_chat_id` is empty. The checkbox
  is also not saved (the field is not rendered). The `sync_labels` flag in storage is
  not auto-cleared until the send succeeds.
- The **Resend unread articles** section (`Recovery / Resend:`) only appears when both
  an outage is recorded AND a valid Telegram chat ID is configured.
- Users without a configured `tg_chat_id` are excluded from `runResend()` iteration
  in global mode (skipped with reason "No Telegram chat ID configured").
- `/start` must be run with the bot before linking; otherwise the bridge returns 404.

## Behaviour details

- **Circuit breaker:** if the bridge fails with a connection error or HTTP ≥ 500,
  further sends are skipped for 60 seconds to avoid hammering a dead endpoint.
  Every skip is logged with the remaining down time; a successful send resets it.
  HTTP 4xx rejections (e.g. 400) are logged but do **not** trip the breaker.
- **Recovery tracking:** the first failure records `failure_timestamp`; the first
  success after it records `recovery_timestamp` (both stored per user).
- **Resend on recovery:** when an outage ends, unread articles that were entered
  during the failure window and carry the configured notify label are re-sent.
  The **Resend unread articles** button appears in the Telegram Alerts settings
  tab whenever an outage is recorded, and `POST backend.php` with
  `method=save&resend=1` triggers the same action programmatically. The window
  is bounded by `recovery_timestamp - 60` so the recovery-triggering article
  itself is excluded. Timestamps are cleared only after a successful resend.
  Note: the plugin settings are per-user (`notify_label`, outage timestamps),
  so resend is scoped to the logged-in user's own unread articles.
- **Timeouts:** connect timeout 3 s, request timeout 5 s.
- **Description:** HTML is stripped; block boundaries become line breaks,
  table cells become spaces. Capped at 500 characters (499 + ellipsis).
- **Images:** `<img>` thumbnails are replaced by full-resolution URLs when
  the thumbnail is wrapped in an `<a href>` pointing at a `.jpg/.png/.webp/
  .gif/.bmp`. Deduplicated, order preserved.
- **Title dedup:** if the title already appears in the description
  (case-insensitive, whitespace-insensitive), it is not repeated in the
  event.
- **Logging:** all plugin logs go to PHP `error_log` with a prepended
  `[MM-DD HH:MM:SS]` timestamp and a `[TG_*]` tag (see `init.php`).

## Auto-recovery / resend (`resend.php`)

`HOOK_UPDATE_TASK` only fires in `update.php --feeds`, not in
`update_daemon2.php --daemon-loop` (the daemon used in production), so
in-plugin auto-recovery cannot be triggered automatically without patching
TT-RSS core. `resend.php` is a standalone CLI script intended to be called
by an external scheduler (host cron) or the in-container background loop to
re-send unread articles that accumulated while the bridge was down.

### Mode detection

The same rule as the rest of the plugin:

- **Global mode** — `TG_ALERTS_ENDPOINT` is set. Outage timestamps are
  stored once under the `__system` user (uid 0) in `ttrss_plugin_storage`;
  `runResend()` iterates all users with a `notify_label` configured and
  resends articles to each user's bridge endpoint.
- **Per-user mode** — `TG_ALERTS_ENDPOINT` is not set. Each user has their
  own endpoint/token/notify_label/outage timestamps. `resend.php` iterates
  every uid that has a `failure_timestamp` recorded in their own
  `ttrss_plugin_storage` row and runs `runResend()` per user.

### Scheduling / usage

**Option A — external host cron (simplest, no container changes):**

```cron
# run every 5 minutes, global mode (TG_ALERTS_ENDPOINT set in container env)
*/5 * * * * docker exec -i ttrss-app su app -c 'php85 /var/www/html/tt-rss/plugins.local/af_telegram_alerts/resend.php'
```

**Option B — in-container background loop (recommended; current setup):**

The `ttrss-updater` container is started with a wrapper entrypoint
(`scripts/updater_with_loop.sh`) that:

1. Starts a background loop running `resend.php` every 5 minutes
2. The loop's stdout/stderr flows to Docker's stdout → `docker logs -f ttrss-updater`
3. `exec`s the original `/opt/tt-rss/updater.sh` (the update daemon)

To use Option B, update the `start_updater()` function in `ttrss.sh`:

```sh
-v "$HOME/Documents/ttrss-plugins/af_telegram_alerts/scripts/updater_with_loop.sh:/opt/tt-rss/updater_with_loop.sh:ro" \
--entrypoint /opt/tt-rss/updater_with_loop.sh \
```

Both options require the one-time migration (`scripts/migrate_create_system_user.sh`)
before the first resend.

#### Why in-container cron is not used

Busybox `crond` (the only cron in the tt-rss image) captures each job's
stdout/stderr into internal pipes and routes it to the mail spool
(`/var/mail/<user>`), not to its own file descriptors. Its own fd 0/1/2 are
`/dev/null`. Consequences:

- Job output never reaches Docker's stdout, so `docker logs -f ttrss-updater`
  stays silent — delivery results are invisible unless you log into the
  container and read the mail spool.
- There is no working MTA in the image, so the captured output is simply
  lost.
- Cron has no way to inherit the wrapper's stdout, and redirecting each job
  into a file reintroduces file-based logging the user explicitly rejected.

A plain background `while ... sleep` loop in the entrypoint shares Docker's
stdout by inheritance, so its output lands in `docker logs` for free — that
is why the loop replaces cron inside the container (external host cron,
Option A, remains fine).

The script outputs JSON to stdout. One object per user in per-user mode
(`{"owner_uid":N, "sent":X, "failed":Y, ...}`), or a single object (plus an
optional `skipped_users` array) in global mode. A `skipped:true` result means
no outage window or no `notify_label` is configured for that scope — not an
error.

### Prerequisites

Before running `resend.php` for the first time, apply the one-time
migration script to create the `__system` user and the unique index on
`ttrss_plugin_storage (owner_uid, name)`:

```
$ docker exec -i ttrss-app su app -s /bin/sh -c 'sh /path/to/migrate_create_system_user.sh'
```

(see `scripts/migrate_create_system_user.sh` in this repo). The script is
idempotent — safe to re-run after schema changes.
