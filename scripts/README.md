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
