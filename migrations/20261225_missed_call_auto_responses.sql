-- Idempotent migration for automatic missed-call SMS responses (#35).
-- Safe to run multiple times; mirrors app_defaults.php.

BEGIN;

CREATE EXTENSION IF NOT EXISTS "uuid-ossp";

CREATE TABLE IF NOT EXISTS webtexting_auto_responses (
    auto_response_uuid uuid NOT NULL DEFAULT uuid_generate_v4(),
    domain_uuid        uuid NOT NULL,
    extension_uuid     uuid NOT NULL,
    local_number       text NOT NULL,
    destination_uuid   uuid,
    template_uuid      uuid,
    template_name      text,
    custom_message     text,
    enabled            boolean NOT NULL DEFAULT true,
    cooldown_minutes   integer NOT NULL DEFAULT 60
                       CHECK (cooldown_minutes BETWEEN 5 AND 1440),
    updated_by         uuid,
    created_at         timestamptz NOT NULL DEFAULT NOW(),
    updated_at         timestamptz NOT NULL DEFAULT NOW(),
    CONSTRAINT webtexting_auto_responses_pkey PRIMARY KEY (auto_response_uuid),
    CONSTRAINT webtexting_auto_responses_domain_ext_num_key UNIQUE (domain_uuid, extension_uuid, local_number)
);

CREATE TABLE IF NOT EXISTS webtexting_missed_call_log (
    xml_cdr_uuid       uuid NOT NULL,
    domain_uuid        uuid NOT NULL,
    extension_uuid     uuid NOT NULL,
    local_number       text NOT NULL,
    caller_number      text NOT NULL,
    sent_message_uuid  uuid,
    status             text NOT NULL
                       CHECK (status IN ('processing', 'sent', 'failed', 'skipped')),
    error_message      text,
    created_at         timestamptz NOT NULL DEFAULT NOW(),
    updated_at         timestamptz NOT NULL DEFAULT NOW(),
    CONSTRAINT webtexting_missed_call_log_pkey PRIMARY KEY (xml_cdr_uuid)
);

CREATE INDEX IF NOT EXISTS idx_webtexting_auto_responses_enabled
    ON webtexting_auto_responses (domain_uuid, local_number)
    WHERE enabled = true;

CREATE INDEX IF NOT EXISTS idx_webtexting_missed_call_cooldown
    ON webtexting_missed_call_log (domain_uuid, local_number, caller_number, created_at DESC)
    WHERE status IN ('sent', 'processing', 'failed');

CREATE INDEX IF NOT EXISTS idx_webtexting_missed_call_rate_limit
    ON webtexting_missed_call_log (domain_uuid, local_number, created_at DESC)
    WHERE status IN ('sent', 'processing', 'failed');

COMMIT;
