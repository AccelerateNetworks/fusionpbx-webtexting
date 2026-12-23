-- Idempotent migration for conversation archiving (#59) and soft-deletion (#92, #106).
-- Safe to run multiple times; mirrors app_defaults.php.

BEGIN;

ALTER TABLE webtexting_threads
    ADD COLUMN IF NOT EXISTS archived_at timestamptz;

ALTER TABLE webtexting_threads
    ADD COLUMN IF NOT EXISTS deleted_at timestamptz;

CREATE INDEX IF NOT EXISTS idx_webtexting_threads_domain_local_last_msg
    ON webtexting_threads (domain_uuid, local_number, last_message DESC);

CREATE INDEX IF NOT EXISTS idx_webtexting_messages_domain_ext_stamp
    ON webtexting_messages (domain_uuid, extension_uuid, start_stamp DESC);

CREATE INDEX IF NOT EXISTS idx_webtexting_last_seen_domain_ext_thread
    ON webtexting_threads_last_seen (domain_uuid, extension_uuid, thread_uuid);

COMMIT;
