# Web Texting Background Workers

All three CLI workers in this directory are **CLI-only** (`PHP_SAPI === 'cli'`), use single-instance PostgreSQL locking / `FOR UPDATE SKIP LOCKED`, and bootstrap FusionPBX from `dirname(__DIR__, 3)`.

## Required Migrations (Run Once Before Enabling Timers)
Run each idempotent SQL file in order (or run FusionPBX **Advanced → Upgrade → App Defaults**):
1. `migrations/20261216_canonical_wire_1nxx.sql`
2. `migrations/20261223_thread_archive_and_soft_delete.sql`
3. `migrations/20261225_scheduled_messages.sql` (#57)
4. `migrations/20261225_missed_call_auto_responses.sql` (#35)
5. `migrations/20261225_unanswered_email_alerts.sql` (#54)

## Cron Installation (`/etc/cron.d/fusionpbx-webtexting`)

```cron
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/sbin:/bin:/usr/sbin:/usr/bin

# #57 Scheduled 1-on-1 SMS dispatcher
* * * * * www-data /usr/bin/php /var/www/fusionpbx/app/webtexting/scripts/process-scheduled-messages.php >> /var/log/fusionpbx-webtexting-workers.log 2>&1

# #35 Automatic missed-call SMS responder
* * * * * www-data /usr/bin/php /var/www/fusionpbx/app/webtexting/scripts/process-missed-call-responses.php >> /var/log/fusionpbx-webtexting-workers.log 2>&1

# #54 Unanswered incoming SMS email alerts (records heartbeat in webtexting_settings)
*/2 * * * * www-data /usr/bin/php /var/www/fusionpbx/app/webtexting/scripts/process-unanswered-email-alerts.php >> /var/log/fusionpbx-webtexting-workers.log 2>&1
```

## Optional Setting for #53 (Voicemail-Email Auto-Provisioning)
Auto-provisioning unmapped inbound DIDs from `v_voicemails.voicemail_mail_to` is **off by default**.
To enable it globally or for a specific domain, add a FusionPBX Default or Domain Setting:
- Category: `webtexting`
- Subcategory: `voicemail_auto_register`
- Type: `boolean`
- Value: `true`
- Enabled: `true`

## Dedicated Service Secret for #106 (`sync-messages.php`)
Service-to-service sync/backfill clients (e.g., Flexisip/Linphone bridge) authenticate with `Authorization: Bearer <token>` or `X-Client-Secret: <token>` using a **dedicated** secret separate from the carrier webhook `acceleratenetworks_inbound_token`:
- Category: `webtexting`
- Subcategory: `webtexting_sync_token`
- Type: `text`
- Value: `<strong random secret>`
- Enabled: `true`

**Sync contract notes:**
- `GET /app/webtexting/sync-messages.php?local_number=1NXXNXXXXXX&since=<ISO-8601>&after_uuid=<uuid>&limit=100`
  - Paginate using `next_cursor.since` + `next_cursor.after_uuid` (do not use `server_time` as a cursor; a bare `since` without `after_uuid` uses `>=`, so deduplicate by `message_uuid`).
  - Apply `deleted_threads` using `tombstone_rule = "delete_messages_at_or_before_deleted_at"` (check `revived: true` so newly arrived post-delete messages are kept).
- `POST /app/webtexting/sync-messages.php` with `{"local_number":"1NXXNXXXXXX","action":"delete","remote_number":"14255550199","watermark":"2026-12-25T10:00:00Z"}`
  - Passing `watermark` (clamped to server `NOW()`) ensures offline deletes never hide newer messages received later.
