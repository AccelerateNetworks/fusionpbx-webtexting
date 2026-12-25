-- Idempotent migration for unanswered incoming SMS email alerts (#54).
-- Safe to run multiple times; mirrors app_defaults.php.

BEGIN;

CREATE EXTENSION IF NOT EXISTS "uuid-ossp";

CREATE TABLE IF NOT EXISTS webtexting_unanswered_alert_settings (
    alert_setting_uuid uuid NOT NULL DEFAULT uuid_generate_v4(),
    domain_uuid        uuid NOT NULL,
    extension_uuid     uuid NOT NULL,
    local_number       text NOT NULL,
    email_address      text NOT NULL DEFAULT '',
    delay_minutes      integer NOT NULL DEFAULT 15
                       CHECK (delay_minutes BETWEEN 5 AND 720),
    cooldown_minutes   integer NOT NULL DEFAULT 60
                       CHECK (cooldown_minutes BETWEEN 15 AND 1440),
    enabled            boolean NOT NULL DEFAULT false,
    enabled_at         timestamptz,
    updated_by         uuid,
    created_at         timestamptz NOT NULL DEFAULT NOW(),
    updated_at         timestamptz NOT NULL DEFAULT NOW(),
    CONSTRAINT webtexting_unanswered_alert_settings_pkey PRIMARY KEY (alert_setting_uuid),
    CONSTRAINT webtexting_unanswered_alert_settings_domain_ext_num_key UNIQUE (domain_uuid, extension_uuid, local_number)
);

ALTER TABLE webtexting_unanswered_alert_settings
    ADD COLUMN IF NOT EXISTS enabled_at timestamptz;

CREATE TABLE IF NOT EXISTS webtexting_unanswered_alert_log (
    message_uuid       uuid NOT NULL,
    domain_uuid        uuid NOT NULL,
    extension_uuid     uuid NOT NULL,
    local_number       text NOT NULL,
    remote_number      text NOT NULL,
    recipient_email    text NOT NULL,
    status             text NOT NULL
                       CHECK (status IN ('processing', 'sent', 'failed', 'skipped')),
    error_message      text,
    created_at         timestamptz NOT NULL DEFAULT NOW(),
    updated_at         timestamptz NOT NULL DEFAULT NOW(),
    CONSTRAINT webtexting_unanswered_alert_log_pkey PRIMARY KEY (message_uuid)
);

CREATE INDEX IF NOT EXISTS idx_webtexting_unanswered_settings_enabled
    ON webtexting_unanswered_alert_settings (domain_uuid, extension_uuid, local_number)
    WHERE enabled = true;

CREATE INDEX IF NOT EXISTS idx_webtexting_unanswered_log_cooldown
    ON webtexting_unanswered_alert_log (domain_uuid, extension_uuid, local_number, remote_number, created_at DESC)
    WHERE status IN ('sent', 'processing');

COMMIT;
