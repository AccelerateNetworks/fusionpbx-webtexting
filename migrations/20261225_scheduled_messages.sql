-- Idempotent migration for scheduled SMS messages (#57).
-- Safe to run multiple times; mirrors app_defaults.php.

BEGIN;

CREATE EXTENSION IF NOT EXISTS "uuid-ossp";

CREATE TABLE IF NOT EXISTS webtexting_scheduled_messages (
    scheduled_message_uuid uuid NOT NULL DEFAULT uuid_generate_v4(),
    domain_uuid            uuid NOT NULL,
    extension_uuid         uuid NOT NULL,
    local_number           text NOT NULL,
    remote_number          text NOT NULL,
    group_uuid             uuid,
    message                text NOT NULL,
    scheduled_at           timestamptz NOT NULL,
    status                 text NOT NULL DEFAULT 'pending'
                           CHECK (status IN ('pending', 'processing', 'sent', 'failed', 'cancelled')),
    error_message          text,
    sent_message_uuid      uuid,
    created_by             uuid,
    created_at             timestamptz NOT NULL DEFAULT NOW(),
    updated_at             timestamptz NOT NULL DEFAULT NOW(),
    sent_at                timestamptz,
    CONSTRAINT webtexting_scheduled_messages_pkey PRIMARY KEY (scheduled_message_uuid)
);

CREATE INDEX IF NOT EXISTS idx_webtexting_scheduled_due
    ON webtexting_scheduled_messages (scheduled_at)
    WHERE status = 'pending';

CREATE INDEX IF NOT EXISTS idx_webtexting_scheduled_ext_convo
    ON webtexting_scheduled_messages (domain_uuid, extension_uuid, remote_number, scheduled_at);

COMMIT;
