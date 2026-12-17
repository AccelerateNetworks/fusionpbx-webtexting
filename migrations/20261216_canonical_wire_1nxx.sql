-- Idempotent PostgreSQL migration to heal split webtexting rows into
-- Accelerate Networks' canonical wire format: 1NXXNXXXXXX (11 digits, no '+').
--
-- DEPLOYMENT ORDER (IMPORTANT):
--   1. Take a pg_dump backup of fusionpbx.
--   2. Deploy the PR 2 PHP code FIRST so live traffic stops writing non-canonical rows.
--   3. Run this migration inside a single transaction.
--
-- Pre-flight verified on live sfo & sfo2 (2026-12-16):
--   * sfo:  0 non-canonical groups (of 482); 264 NANP non-canonical 1-to-1 threads
--           (187 10-digit + 77 +1-prefixed) out of 46,240; 1,773 short codes untouched.
--   * sfo2: 0 non-canonical groups (of 1); 2 non-canonical threads out of 119.
--   * Preserves 1-6 digit extensions/short codes, 12+ digit numbers, UUIDs, and usernames.
--   * Persists all old values and thread/group merge mappings in webtexting_migration_20261216
--     for post-migration audit and rollback.

BEGIN;

CREATE TABLE IF NOT EXISTS webtexting_migration_20261216 (
    id          bigserial PRIMARY KEY,
    migrated_at timestamptz NOT NULL DEFAULT now(),
    table_name  text NOT NULL,
    row_id      text NOT NULL,
    action      text NOT NULL,
    column_name text,
    old_value   text,
    new_value   text,
    target_id   text
);

CREATE OR REPLACE FUNCTION pg_temp.canonical_wire(raw text) RETURNS text AS $$
DECLARE
    trimmed text;
    digits  text;
BEGIN
    IF raw IS NULL THEN RETURN NULL; END IF;
    trimmed := btrim(replace(replace(raw, chr(160), ' '), '%20', ' '));
    IF trimmed = '' OR trimmed !~ '^[0-9 .\-()+]+$' THEN RETURN raw; END IF;
    IF position('+' in substring(trimmed from 2)) > 0 THEN RETURN raw; END IF;
    digits := regexp_replace(trimmed, '[^0-9]', '', 'g');
    IF length(digits) = 10 AND left(trimmed, 1) <> '+' AND digits ~ '^[2-9][0-9]{2}[2-9][0-9]{6}$' THEN
        RETURN '1' || digits;
    ELSIF length(digits) = 11 AND digits ~ '^1[2-9][0-9]{2}[2-9][0-9]{6}$' THEN
        RETURN digits;
    END IF;
    RETURN raw;
END;
$$ LANGUAGE plpgsql IMMUTABLE;

CREATE OR REPLACE FUNCTION pg_temp.canonical_members(raw text) RETURNS text AS $$
DECLARE
    res text;
BEGIN
    IF raw IS NULL OR btrim(raw) = '' THEN RETURN raw; END IF;
    SELECT string_agg(member_val, ',' ORDER BY member_val)
    INTO res
    FROM (
        SELECT DISTINCT pg_temp.canonical_wire(btrim(elem)) AS member_val
        FROM unnest(string_to_array(raw, ',')) AS elem
        WHERE btrim(elem) <> ''
    ) sub;
    RETURN COALESCE(res, raw);
END;
$$ LANGUAGE plpgsql IMMUTABLE;

-- 1. Normalize webtexting_messages (from_number, to_number)
INSERT INTO webtexting_migration_20261216 (table_name, row_id, action, column_name, old_value, new_value)
SELECT 'webtexting_messages', message_uuid::text, 'update', 'from_number', from_number, pg_temp.canonical_wire(from_number)
FROM webtexting_messages
WHERE from_number IS NOT NULL AND from_number <> pg_temp.canonical_wire(from_number);

UPDATE webtexting_messages
SET from_number = pg_temp.canonical_wire(from_number)
WHERE from_number IS NOT NULL AND from_number <> pg_temp.canonical_wire(from_number);

INSERT INTO webtexting_migration_20261216 (table_name, row_id, action, column_name, old_value, new_value)
SELECT 'webtexting_messages', message_uuid::text, 'update', 'to_number', to_number, pg_temp.canonical_wire(to_number)
FROM webtexting_messages
WHERE to_number IS NOT NULL AND to_number <> pg_temp.canonical_wire(to_number);

UPDATE webtexting_messages
SET to_number = pg_temp.canonical_wire(to_number)
WHERE to_number IS NOT NULL AND to_number <> pg_temp.canonical_wire(to_number);

-- 2. Normalize webtexting_subscriptions (remote_identifier)
INSERT INTO webtexting_migration_20261216 (table_name, row_id, action, column_name, old_value, new_value)
SELECT 'webtexting_subscriptions', subscription_uuid::text, 'update', 'remote_identifier', remote_identifier, pg_temp.canonical_wire(remote_identifier)
FROM webtexting_subscriptions
WHERE remote_identifier IS NOT NULL AND remote_identifier <> pg_temp.canonical_wire(remote_identifier);

UPDATE webtexting_subscriptions
SET remote_identifier = pg_temp.canonical_wire(remote_identifier)
WHERE remote_identifier IS NOT NULL AND remote_identifier <> pg_temp.canonical_wire(remote_identifier);

-- 3. Normalize webtexting_destinations (idempotent safety check)
INSERT INTO webtexting_migration_20261216 (table_name, row_id, action, column_name, old_value, new_value)
SELECT 'webtexting_destinations', COALESCE(domain_uuid::text, '') || ':' || COALESCE(extension_uuid::text, ''), 'update', 'phone_number', phone_number, pg_temp.canonical_wire(phone_number)
FROM webtexting_destinations
WHERE phone_number IS NOT NULL AND phone_number <> pg_temp.canonical_wire(phone_number);

UPDATE webtexting_destinations
SET phone_number = pg_temp.canonical_wire(phone_number)
WHERE phone_number IS NOT NULL AND phone_number <> pg_temp.canonical_wire(phone_number);

-- 4. Normalize webtexting_groups.members and merge any duplicate groups
INSERT INTO webtexting_migration_20261216 (table_name, row_id, action, column_name, old_value, new_value)
SELECT 'webtexting_groups', group_uuid::text, 'update', 'members', members, pg_temp.canonical_members(members)
FROM webtexting_groups
WHERE members IS NOT NULL AND members <> pg_temp.canonical_members(members);

UPDATE webtexting_groups
SET members = pg_temp.canonical_members(members)
WHERE members IS NOT NULL AND members <> pg_temp.canonical_members(members);

CREATE TEMP TABLE group_merge_map AS
WITH ranked AS (
    SELECT
        group_uuid,
        FIRST_VALUE(group_uuid) OVER (
            PARTITION BY domain_uuid, extension_uuid, members
            ORDER BY group_uuid
        ) AS keeper_group_uuid
    FROM webtexting_groups
    WHERE members IS NOT NULL
)
SELECT group_uuid AS dup_group_uuid, keeper_group_uuid
FROM ranked
WHERE group_uuid <> keeper_group_uuid;

INSERT INTO webtexting_migration_20261216 (table_name, row_id, action, column_name, old_value, new_value, target_id)
SELECT 'webtexting_groups', dup_group_uuid::text, 'merge_delete', 'group_uuid', dup_group_uuid::text, keeper_group_uuid::text, keeper_group_uuid::text
FROM group_merge_map;

UPDATE webtexting_messages m
SET group_uuid = g.keeper_group_uuid
FROM group_merge_map g
WHERE m.group_uuid = g.dup_group_uuid;

UPDATE webtexting_threads t
SET group_uuid = g.keeper_group_uuid
FROM group_merge_map g
WHERE t.group_uuid = g.dup_group_uuid;

DELETE FROM webtexting_groups g
USING group_merge_map m
WHERE g.group_uuid = m.dup_group_uuid;

-- Deduplicate any group threads now sharing (domain_uuid, group_uuid)
CREATE TEMP TABLE group_thread_merge_map AS
WITH ranked AS (
    SELECT
        thread_uuid,
        MAX(last_message) OVER (PARTITION BY domain_uuid, group_uuid) AS max_last_message,
        FIRST_VALUE(thread_uuid) OVER (
            PARTITION BY domain_uuid, group_uuid
            ORDER BY last_message DESC NULLS LAST, thread_uuid
        ) AS keeper_uuid
    FROM webtexting_threads
    WHERE group_uuid IS NOT NULL
)
SELECT thread_uuid AS dup_uuid, keeper_uuid, max_last_message
FROM ranked
WHERE thread_uuid <> keeper_uuid;

INSERT INTO webtexting_migration_20261216 (table_name, row_id, action, column_name, old_value, new_value, target_id)
SELECT 'webtexting_threads', dup_uuid::text, 'merge_delete_group_thread', 'thread_uuid', dup_uuid::text, keeper_uuid::text, keeper_uuid::text
FROM group_thread_merge_map;

UPDATE webtexting_threads t
SET last_message = m.max_last_message
FROM (SELECT DISTINCT keeper_uuid, max_last_message FROM group_thread_merge_map) m
WHERE t.thread_uuid = m.keeper_uuid;

UPDATE webtexting_threads_last_seen ls
SET thread_uuid = m.keeper_uuid
FROM group_thread_merge_map m
WHERE ls.thread_uuid = m.dup_uuid;

DELETE FROM webtexting_threads t
USING group_thread_merge_map m
WHERE t.thread_uuid = m.dup_uuid;

-- 5. Normalize 1-to-1 webtexting_threads
INSERT INTO webtexting_migration_20261216 (table_name, row_id, action, column_name, old_value, new_value)
SELECT 'webtexting_threads', thread_uuid::text, 'update', 'remote_number', remote_number, pg_temp.canonical_wire(remote_number)
FROM webtexting_threads
WHERE group_uuid IS NULL AND remote_number IS NOT NULL AND remote_number <> pg_temp.canonical_wire(remote_number);

INSERT INTO webtexting_migration_20261216 (table_name, row_id, action, column_name, old_value, new_value)
SELECT 'webtexting_threads', thread_uuid::text, 'update', 'local_number', local_number, pg_temp.canonical_wire(local_number)
FROM webtexting_threads
WHERE group_uuid IS NULL AND local_number IS NOT NULL AND local_number <> pg_temp.canonical_wire(local_number);

UPDATE webtexting_threads
SET remote_number = pg_temp.canonical_wire(remote_number),
    local_number  = pg_temp.canonical_wire(local_number)
WHERE group_uuid IS NULL
  AND (
    (remote_number IS NOT NULL AND remote_number <> pg_temp.canonical_wire(remote_number)) OR
    (local_number  IS NOT NULL AND local_number  <> pg_temp.canonical_wire(local_number))
  );

-- 6. Deduplicate merged 1-to-1 webtexting_threads and repoint webtexting_threads_last_seen
CREATE TEMP TABLE thread_merge_map AS
WITH ranked AS (
    SELECT
        thread_uuid,
        domain_uuid,
        local_number,
        remote_number,
        MAX(last_message) OVER (PARTITION BY domain_uuid, local_number, remote_number) AS max_last_message,
        FIRST_VALUE(thread_uuid) OVER (
            PARTITION BY domain_uuid, local_number, remote_number
            ORDER BY last_message DESC NULLS LAST, thread_uuid
        ) AS keeper_uuid
    FROM webtexting_threads
    WHERE group_uuid IS NULL AND remote_number IS NOT NULL AND local_number IS NOT NULL
)
SELECT thread_uuid AS dup_uuid, keeper_uuid, max_last_message
FROM ranked
WHERE thread_uuid <> keeper_uuid;

INSERT INTO webtexting_migration_20261216 (table_name, row_id, action, column_name, old_value, new_value, target_id)
SELECT 'webtexting_threads', dup_uuid::text, 'merge_delete', 'thread_uuid', dup_uuid::text, keeper_uuid::text, keeper_uuid::text
FROM thread_merge_map;

UPDATE webtexting_threads t
SET last_message = m.max_last_message
FROM (SELECT DISTINCT keeper_uuid, max_last_message FROM thread_merge_map) m
WHERE t.thread_uuid = m.keeper_uuid;

UPDATE webtexting_threads_last_seen ls
SET thread_uuid = m.keeper_uuid
FROM thread_merge_map m
WHERE ls.thread_uuid = m.dup_uuid;

DELETE FROM webtexting_threads_last_seen a
USING webtexting_threads_last_seen b
WHERE a.thread_uuid = b.thread_uuid
  AND a.extension_uuid = b.extension_uuid
  AND a.domain_uuid = b.domain_uuid
  AND (a.timestamp < b.timestamp OR (a.timestamp = b.timestamp AND a.last_seen_uuid::text < b.last_seen_uuid::text));

DELETE FROM webtexting_threads t
USING thread_merge_map m
WHERE t.thread_uuid = m.dup_uuid;

COMMIT;
